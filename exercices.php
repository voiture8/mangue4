<?php
require_once __DIR__ . '/auth_guard.php';

// Création des exercices comptables (période de début et de fin), d'après la date du jour.
// Règle SYSCOHADA : exercice de 12 mois, du 1er janvier au 31 décembre. Seul le premier exercice peut être
// plus court (activité commencée en cours d'année) ou aller jusqu'au 31 décembre de l'année suivante
// s'il commence au second semestre. Chaque exercice commence le lendemain de la fin du précédent.

// L'exercice suivant peut être préparé au plus tôt ce nombre de mois avant son début.
const DELAI_PREPARATION_MOIS = 3;

$pdo = null;
$erreur = '';
$succes = '';
$exercices = [];
$clotures = [];
$aujourdhui = new DateTimeImmutable('today');
$proposition = null;
$saisie = null;

function echapperExo($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function dateExo(string $date): string
{
    $objet = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $objet ? $objet->format('d/m/Y') : $date;
}

function moisFrancais(DateTimeImmutable $date): string
{
    $mois = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return (int) $date->format('j') . ' ' . $mois[(int) $date->format('n')] . ' ' . $date->format('Y');
}

// Proposition d'après la date du jour et les exercices existants.
function proposerExercice(array $exercices, DateTimeImmutable $aujourdhui): array
{
    if ($exercices) {
        $dernier = end($exercices);
        $debut = (new DateTimeImmutable($dernier['date_fin']))->modify('+1 day');
        $fin = new DateTimeImmutable($debut->format('Y') . '-12-31');
        return ['debut' => $debut, 'fin' => $fin, 'premier' => false];
    }
    // Premier exercice : l'exercice civil en cours.
    return [
        'debut' => new DateTimeImmutable($aujourdhui->format('Y') . '-01-01'),
        'fin' => new DateTimeImmutable($aujourdhui->format('Y') . '-12-31'),
        'premier' => true,
    ];
}

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS exercices_periodes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        exercice SMALLINT UNSIGNED NOT NULL,
        libelle VARCHAR(100) NOT NULL,
        date_debut DATE NOT NULL,
        date_fin DATE NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_exercices_periodes_exercice (exercice),
        UNIQUE KEY uq_exercices_periodes_debut (date_debut)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS exercices_comptables (
        exercice SMALLINT UNSIGNED NOT NULL, date_cloture DATE NOT NULL, date_ouverture DATE NOT NULL,
        resultat_net DECIMAL(15,2) NOT NULL DEFAULT 0, piece_cloture INT NULL, piece_ouverture INT NOT NULL,
        utilisateur_id BIGINT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (exercice)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    monnaieInstallerColonnes($pdo);
    if (!isset($_SESSION['csrf_exercices'])) {
        $_SESSION['csrf_exercices'] = bin2hex(random_bytes(32));
    }
    $charger = static fn() => $pdo->query('SELECT * FROM exercices_periodes ORDER BY date_debut')->fetchAll();
    $exercices = $charger();
    $clotures = array_map('intval', $pdo->query('SELECT exercice FROM exercices_comptables')->fetchAll(PDO::FETCH_COLUMN));

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = $_POST['csrf_token'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf_exercices'], $csrf)) {
            throw new RuntimeException('La session du formulaire a expiré. Rechargez la page puis réessayez.');
        }
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'creer') {
            $saisie = [
                'libelle' => trim((string) ($_POST['libelle'] ?? '')),
                'date_debut' => trim((string) ($_POST['date_debut'] ?? '')),
                'date_fin' => trim((string) ($_POST['date_fin'] ?? '')),
                'devise' => strtoupper(trim((string) ($_POST['devise'] ?? ''))),
                'longueur_comptes' => (int) ($_POST['longueur_comptes'] ?? 0),
                'taux_tva' => trim((string) ($_POST['taux_tva'] ?? '')),
                'systeme' => (string) ($_POST['systeme'] ?? ''),
            ];
            if (!isset(systemesComptables()[$saisie['systeme']])) {
                throw new RuntimeException('Choisissez le système comptable : système normal ou système minimal de trésorerie.');
            }
            $monnaies = monnaieListe();
            if (!isset($monnaies[$saisie['devise']])) {
                throw new RuntimeException('Choisissez la monnaie de tenue des comptes dans la liste.');
            }
            if (!in_array($saisie['longueur_comptes'], monnaieLongueursComptes(), true)) {
                throw new RuntimeException('Choisissez la longueur des comptes : 6 ou 8 chiffres.');
            }
            $texteTva = str_replace([',', ' '], ['.', ''], $saisie['taux_tva']);
            if ($texteTva === '' || !is_numeric($texteTva) || (float) $texteTva < 0 || (float) $texteTva > 100) {
                throw new RuntimeException('Le taux de TVA doit être un nombre entre 0 et 100.');
            }
            $tauxTvaSaisi = round((float) $texteTva, 2);
            $debut = DateTimeImmutable::createFromFormat('!Y-m-d', $saisie['date_debut']);
            $fin = DateTimeImmutable::createFromFormat('!Y-m-d', $saisie['date_fin']);
            if (!$debut || $debut->format('Y-m-d') !== $saisie['date_debut'] || !$fin || $fin->format('Y-m-d') !== $saisie['date_fin']) {
                throw new RuntimeException('Saisissez une date de début et une date de fin valides.');
            }
            if ($fin <= $debut) {
                throw new RuntimeException('La date de fin doit être postérieure à la date de début.');
            }
            if ($fin->format('m-d') !== '12-31') {
                throw new RuntimeException('Un exercice SYSCOHADA se termine le 31 décembre.');
            }
            $premier = !$exercices;
            if ($premier) {
                $finMax = (int) $debut->format('n') >= 7 ? (int) $debut->format('Y') + 1 : (int) $debut->format('Y');
                if ((int) $fin->format('Y') > $finMax || (int) $fin->format('Y') < (int) $debut->format('Y')) {
                    throw new RuntimeException($finMax > (int) $debut->format('Y')
                        ? 'Le premier exercice commençant au second semestre peut se terminer au 31/12/' . $debut->format('Y') . ' ou au 31/12/' . $finMax . '.'
                        : 'Le premier exercice doit se terminer le 31/12/' . $debut->format('Y') . ' (il ne peut dépasser l’année que s’il commence au second semestre).');
                }
            } else {
                $dernier = end($exercices);
                $debutAttendu = (new DateTimeImmutable($dernier['date_fin']))->modify('+1 day');
                if ($debut != $debutAttendu) {
                    throw new RuntimeException('L’exercice doit commencer le ' . $debutAttendu->format('d/m/Y') . ', lendemain de la fin de l’exercice précédent.');
                }
                if ($debut->format('m-d') !== '01-01' || $fin->format('Y') !== $debut->format('Y')) {
                    throw new RuntimeException('Après le premier exercice, chaque exercice dure 12 mois, du 1er janvier au 31 décembre.');
                }
            }
            // En tenant compte de la date du jour.
            if ($premier) {
                // Le premier exercice est l'exercice en cours : il doit contenir la date du jour.
                if ($debut > $aujourdhui || $fin < $aujourdhui) {
                    throw new RuntimeException('Le premier exercice doit contenir la date du jour (' . $aujourdhui->format('d/m/Y')
                        . ') : il commence au plus tard aujourd’hui et se termine au plus tôt le 31/12/' . $aujourdhui->format('Y') . '.');
                }
            } else {
                // L'exercice suivant ne se prépare que dans les 3 derniers mois de l'exercice en cours.
                $ouverture = $debut->modify('-' . DELAI_PREPARATION_MOIS . ' months');
                if ($aujourdhui < $ouverture) {
                    throw new RuntimeException('Il est trop tôt pour créer l’exercice ' . $fin->format('Y') . ' : il pourra être préparé à partir du '
                        . $ouverture->format('d/m/Y') . ' (' . DELAI_PREPARATION_MOIS . ' mois avant son début).');
                }
            }
            $annee = (int) $fin->format('Y');
            if (in_array($annee, array_map(static fn($e) => (int) $e['exercice'], $exercices), true)) {
                throw new RuntimeException('L’exercice ' . $annee . ' existe déjà.');
            }
            $libelle = $saisie['libelle'] !== '' ? $saisie['libelle'] : 'Exercice ' . $annee;
            if (mb_strlen($libelle) > 100) {
                throw new RuntimeException('Le libellé ne doit pas dépasser 100 caractères.');
            }
            $pdo->prepare('INSERT INTO exercices_periodes (exercice, libelle, date_debut, date_fin, devise, decimales, longueur_comptes, taux_tva, systeme)
                VALUES (:exercice, :libelle, :debut, :fin, :devise, :decimales, :longueur, :tva, :systeme)')
                ->execute([
                    ':exercice' => $annee, ':libelle' => $libelle, ':debut' => $saisie['date_debut'], ':fin' => $saisie['date_fin'],
                    ':devise' => $saisie['devise'], ':decimales' => $monnaies[$saisie['devise']][1], ':longueur' => $saisie['longueur_comptes'],
                    ':tva' => number_format($tauxTvaSaisi, 2, '.', ''), ':systeme' => $saisie['systeme'],
                ]);
            $aujourdhuiCreation = date('Y-m-d');
            if ($aujourdhuiCreation >= $saisie['date_debut'] && $aujourdhuiCreation <= $saisie['date_fin']) {
                try {
                    $pdo->prepare('UPDATE facturation_parametres SET taux_tva = :taux WHERE id = 1')
                        ->execute([':taux' => number_format($tauxTvaSaisi, 2, '.', '')]);
                } catch (PDOException $e) {
                    // facturation pas encore paramétrée
                }
            }
            $message = 'Exercice « ' . $libelle . ' » créé : du ' . $debut->format('d/m/Y') . ' au ' . $fin->format('d/m/Y')
                . ', tenu en ' . $monnaies[$saisie['devise']][0] . ' (' . $saisie['devise'] . ', '
                . ($monnaies[$saisie['devise']][1] === 0 ? 'sans décimales' : $monnaies[$saisie['devise']][1] . ' décimales')
                . '), comptes à ' . $saisie['longueur_comptes'] . ' chiffres, TVA à ' . tauxTvaFormate($tauxTvaSaisi) . ' %, '
                . ($saisie['systeme'] === 'smt' ? 'système minimal de trésorerie' : 'système normal') . '.';
            if ($premier) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE date IS NOT NULL AND date < :debut');
                $stmt->execute([':debut' => $saisie['date_debut']]);
                $anterieures = (int) $stmt->fetchColumn();
                if ($anterieures > 0) {
                    $message .= ' Attention : ' . $anterieures . ' écriture(s) sont datées avant le début de ce premier exercice.';
                }
            }
        } elseif ($action === 'reglages') {
            // Monnaie et longueur des comptes d'un exercice non clôturé.
            $message = monnaieModifierReglages($pdo, (int) ($_POST['id'] ?? 0),
                (string) ($_POST['devise'] ?? ''), (int) ($_POST['longueur_comptes'] ?? 0));
            if (isset($_POST['systeme'])) {
                $message .= ' ' . systemeModifier($pdo, (int) ($_POST['id'] ?? 0), (string) $_POST['systeme']);
            }
            if (isset($_POST['taux_tva'])) {
                $message .= ' ' . tvaModifierTaux($pdo, (int) ($_POST['id'] ?? 0), $_POST['taux_tva']);
            }
        } elseif ($action === 'supprimer') {
            $id = (int) ($_POST['id'] ?? 0);
            $dernier = $exercices ? end($exercices) : null;
            if (!$dernier || (int) $dernier['id'] !== $id) {
                throw new RuntimeException('Seul le dernier exercice créé peut être supprimé.');
            }
            if (in_array((int) $dernier['exercice'], $clotures, true)) {
                throw new RuntimeException('Cet exercice est clôturé : il ne peut pas être supprimé.');
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM comptes_syscohada8 WHERE date BETWEEN :debut AND :fin AND (debit <> 0 OR credit <> 0)");
            $stmt->execute([':debut' => $dernier['date_debut'], ':fin' => $dernier['date_fin']]);
            $nombre = (int) $stmt->fetchColumn();
            if ($nombre > 0) {
                throw new RuntimeException('Cet exercice contient ' . $nombre . ' écriture(s) : il ne peut pas être supprimé.');
            }
            $pdo->prepare('DELETE FROM exercices_periodes WHERE id = :id')->execute([':id' => $id]);
            $message = 'Exercice « ' . $dernier['libelle'] . ' » supprimé.';
        } else {
            throw new RuntimeException('Action non reconnue.');
        }
        $_SESSION['flash_exercices'] = $message;
        header('Location: exercices.php', true, 303);
        exit;
    }
} catch (Throwable $exception) {
    $messageMetier = $exception instanceof RuntimeException && !($exception instanceof PDOException);
    if (!$messageMetier) {
        error_log('Exercices : ' . $exception->getMessage());
    }
    $erreur = $messageMetier ? $exception->getMessage() : 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}

if (!empty($_SESSION['flash_exercices'])) {
    $succes = (string) $_SESSION['flash_exercices'];
    unset($_SESSION['flash_exercices']);
}

// État de chaque exercice par rapport à la date du jour.
$exerciceEnCours = null;
$lignes = [];
foreach ($exercices as $exercice) {
    $debut = new DateTimeImmutable($exercice['date_debut']);
    $fin = new DateTimeImmutable($exercice['date_fin']);
    $duree = (int) $debut->diff($fin)->days + 1;
    $mois = (int) round($duree / 30.44);
    if (in_array((int) $exercice['exercice'], $clotures, true)) {
        $etat = ['Clôturé', 'clos'];
    } elseif ($aujourdhui < $debut) {
        $etat = ['À venir', 'avenir'];
    } elseif ($aujourdhui > $fin) {
        $etat = ['Terminé, à clôturer', 'retard'];
    } else {
        $etat = ['En cours', 'encours'];
        $ecoules = (int) $debut->diff($aujourdhui)->days + 1;
        $exerciceEnCours = $exercice + [
            'ecoules' => $ecoules,
            'restants' => $duree - $ecoules,
            'duree' => $duree,
            'pourcentage' => (int) floor($ecoules * 100 / $duree),
        ];
    }
    $lignes[] = $exercice + ['duree_jours' => $duree, 'duree_mois' => $mois, 'etat' => $etat];
}
$proposition = proposerExercice($exercices, $aujourdhui);
$ouvertureProposition = $proposition['debut']->modify('-' . DELAI_PREPARATION_MOIS . ' months');
$propositionPossible = $proposition['premier'] || $aujourdhui >= $ouvertureProposition;
// Monnaie et longueur proposées : celles du dernier exercice (sinon franc guinéen, 8 chiffres).
$dernierExercice = $exercices ? end($exercices) : null;
$valeurs = $saisie ?? [
    'libelle' => 'Exercice ' . $proposition['fin']->format('Y'),
    'date_debut' => $proposition['debut']->format('Y-m-d'),
    'date_fin' => $proposition['fin']->format('Y-m-d'),
    'devise' => (string) ($dernierExercice['devise'] ?? 'GNF'),
    'longueur_comptes' => (int) ($dernierExercice['longueur_comptes'] ?? 8),
    'taux_tva' => tauxTvaFormate((float) ($dernierExercice['taux_tva'] ?? 18)),
    'systeme' => ($dernierExercice['systeme'] ?? 'normal') === 'smt' ? 'smt' : 'normal',
];
$monnaiesDisponibles = monnaieListe();
$aucunExerciceCouvreAujourdhui = $exerciceEnCours === null;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Créer un exercice</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .exo-wrap { width: min(1100px, calc(100% - 32px)); margin: 28px auto 60px; }
  .exo-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .exo-card h1, .exo-card h2 { margin: 0 0 10px; color: #333; }
  .exo-card p { color: #555; line-height: 1.55; }
  .exo-aujourdhui { color: #444; font-size: 15px; }
  .exo-form { display: grid; grid-template-columns: 2fr 1fr 1fr 1fr; gap: 14px; align-items: end; margin-top: 16px; }
  .exo-form label { display: grid; gap: 6px; font-weight: 600; color: #444; }
  .exo-form input, .exo-form select { box-sizing: border-box; width: 100%; min-height: 40px; padding: 8px 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .exo-form .resume { grid-column: 1 / -1; color: #555; font-size: 14px; }
  .bouton { min-height: 40px; padding: 9px 18px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton:hover { background: #d9690b; }
  .bouton-outline { min-height: 32px; padding: 5px 11px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font-weight: 600; cursor: pointer; }
  .notice { margin: 14px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .notice.warn { background: #fdf5e4; color: #6b4b07; }
  .encours-box { display: grid; gap: 10px; padding: 16px 18px; border: 1px solid #d4d4d4; border-left: 6px solid #f28c1b; border-radius: 6px; background: #fff; }
  .encours-box strong { font-size: 20px; }
  .barre { height: 14px; border-radius: 7px; background: #e6e6e6; overflow: hidden; }
  .barre span { display: block; height: 100%; background: #f28c1b; }
  .encours-chiffres { display: flex; flex-wrap: wrap; gap: 8px 22px; color: #555; }
  .exo-table { width: 100%; border-collapse: collapse; background: #fff; }
  .exo-table th, .exo-table td { padding: 8px 7px; border: 1px solid #d2d2d2; text-align: left; white-space: nowrap; }
  .exo-table th { background: #686868; color: #fff; }
  .exo-table td.num { text-align: right; }
  .exo-table tr.ligne-encours td { background: #fdf0e3; }
  .etat { display: inline-block; padding: 3px 8px; border-radius: 3px; font-size: 12px; font-weight: 700; }
  .etat.encours { background: #fdf0e3; color: #a14d00; border: 1px solid #f2b77a; }
  .etat.avenir { background: #e9e9f3; color: #45456c; }
  .etat.retard { background: #f6e5e5; color: #832d2d; }
  .etat.clos { background: #e7e7e7; color: #555; }
  .table-scroll { overflow-x: auto; }
  .exo-reglages { display: inline; margin: 0; }
  .exo-table select[form] { min-height: 32px; padding: 4px 6px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; font-size: 13px; max-width: 100%; }
  .exo-table select[name="devise"][form] { max-width: 170px; }
  .exo-table input.exo-tva { box-sizing: border-box; width: 62px; min-height: 32px; padding: 4px 6px; border: 1px solid #aaa; border-radius: 4px; font: inherit; font-size: 13px; }
  .exo-cellule-tva { white-space: nowrap; }
  .exo-actions { display: flex; flex-direction: column; gap: 4px; align-items: stretch; }
  .exo-actions form { margin: 0; }
  .exo-actions .bouton-outline { min-height: 32px; padding: 4px 10px; font-size: 13px; }
  .exo-table td.exo-reglage, .exo-table td.exo-cellule-tva { padding: 6px 8px; }
  .empty { padding: 20px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
  @media (max-width: 800px) { .exo-wrap { width: calc(100% - 20px); margin-top: 16px; } .exo-card { padding: 17px; } .exo-form { grid-template-columns: 1fr; } }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">Créer un exercice</div>
<main class="exo-wrap">
  <section class="exo-card">
    <h1>Exercices comptables</h1>
    <p class="exo-aujourdhui">Nous sommes le <strong><?php echo echapperExo(moisFrancais($aujourdhui)); ?></strong>.</p>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo echapperExo($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo echapperExo($erreur); ?></div><?php endif; ?>
    <?php if ($exerciceEnCours): ?>
      <div class="encours-box">
        <span>Exercice en cours : <strong><?php echo echapperExo($exerciceEnCours['libelle']); ?></strong> — du <?php echo echapperExo(dateExo($exerciceEnCours['date_debut'])); ?> au <?php echo echapperExo(dateExo($exerciceEnCours['date_fin'])); ?></span>
        <div class="barre" role="progressbar" aria-valuenow="<?php echo (int) $exerciceEnCours['pourcentage']; ?>" aria-valuemin="0" aria-valuemax="100"><span style="width: <?php echo (int) $exerciceEnCours['pourcentage']; ?>%"></span></div>
        <div class="encours-chiffres">
          <span><?php echo (int) $exerciceEnCours['pourcentage']; ?> % écoulé</span>
          <span><?php echo (int) $exerciceEnCours['ecoules']; ?> jour(s) écoulé(s) sur <?php echo (int) $exerciceEnCours['duree']; ?></span>
          <span><?php echo (int) $exerciceEnCours['restants']; ?> jour(s) avant la clôture</span>
        </div>
      </div>
    <?php elseif ($exercices): ?>
      <div class="notice warn">Aucun exercice ne couvre la date du jour : créez l’exercice <?php echo echapperExo($proposition['fin']->format('Y')); ?> ci-dessous.</div>
    <?php else: ?>
      <div class="notice warn">Aucun exercice n’est encore défini. L’exercice proposé ci-dessous correspond à l’année en cours.</div>
    <?php endif; ?>
  </section>

  <section class="exo-card">
    <h2><?php echo $proposition['premier'] ? 'Créer le premier exercice' : 'Créer l’exercice suivant'; ?></h2>
    <?php if ($proposition['premier']): ?>
      <p>Un exercice dure 12 mois, du 1er janvier au 31 décembre. Si l’activité a démarré en cours d’année, indiquez la date de démarrage : le premier exercice se termine alors au 31 décembre de la même année, ou de l’année suivante s’il commence au second semestre (à partir du 1er juillet). Le premier exercice doit contenir la date du jour (<?php echo echapperExo($aujourdhui->format('d/m/Y')); ?>) : c’est l’exercice en cours.</p>
    <?php else: ?>
      <p>L’exercice suivant commence le lendemain de la fin du précédent et se termine le 31 décembre. Il peut être préparé au plus tôt <?php echo DELAI_PREPARATION_MOIS; ?> mois avant son début.</p>
    <?php endif; ?>
    <?php if (!$propositionPossible): ?>
      <div class="notice warn">L’exercice <?php echo echapperExo($proposition['fin']->format('Y')); ?> pourra être créé à partir du <?php echo echapperExo(moisFrancais($ouvertureProposition)); ?>.</div>
    <?php else: ?>
      <form method="post" class="exo-form" id="form-exercice">
        <input type="hidden" name="csrf_token" value="<?php echo echapperExo($_SESSION['csrf_exercices'] ?? ''); ?>">
        <input type="hidden" name="action" value="creer">
        <label>Libellé
          <input type="text" name="libelle" maxlength="100" value="<?php echo echapperExo($valeurs['libelle']); ?>">
        </label>
        <label>Date de début
          <input type="date" name="date_debut" id="date_debut" value="<?php echo echapperExo($valeurs['date_debut']); ?>" <?php echo $proposition['premier'] ? 'max="' . $aujourdhui->format('Y-m-d') . '"' : 'readonly'; ?> required>
        </label>
        <label>Date de fin
          <input type="date" name="date_fin" id="date_fin" value="<?php echo echapperExo($valeurs['date_fin']); ?>" required>
        </label>
        <label>Monnaie de tenue des comptes
          <select name="devise" required>
            <?php foreach ($monnaiesDisponibles as $code => [$nomMonnaie, $decimalesMonnaie]): ?>
              <option value="<?php echo echapperExo($code); ?>" <?php echo $valeurs['devise'] === $code ? 'selected' : ''; ?>>
                <?php echo echapperExo($code . ' — ' . $nomMonnaie . ($decimalesMonnaie === 0 ? ' (sans décimales)' : ' (' . $decimalesMonnaie . ' décimales)')); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Longueur des comptes
          <select name="longueur_comptes" required>
            <?php foreach (monnaieLongueursComptes() as $longueurPossible): ?>
              <option value="<?php echo $longueurPossible; ?>" <?php echo (int) $valeurs['longueur_comptes'] === $longueurPossible ? 'selected' : ''; ?>><?php echo $longueurPossible; ?> chiffres<?php echo $longueurPossible === 6 ? ' (ex. 601100)' : ' (ex. 60110000)'; ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Système comptable
          <select name="systeme" required>
            <?php foreach (systemesComptables() as $codeSysteme => $nomSysteme): ?>
              <option value="<?php echo $codeSysteme; ?>" <?php echo ($valeurs['systeme'] ?? 'normal') === $codeSysteme ? 'selected' : ''; ?>><?php echo echapperExo($nomSysteme); ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Taux de TVA (%)
          <input type="number" name="taux_tva" min="0" max="100" step="0.01" required value="<?php echo echapperExo(str_replace(',', '.', (string) $valeurs['taux_tva'])); ?>">
        </label>
        <button class="bouton" type="submit">Créer l’exercice</button>
        <div class="resume" id="resume"></div>
      </form>
    <?php endif; ?>
  </section>

  <section class="exo-card">
    <h2>Exercices définis</h2>
    <?php if (!$lignes): ?>
      <div class="empty">Aucun exercice défini.</div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="exo-table">
          <thead><tr><th>Exercice</th><th>Libellé</th><th>Début</th><th>Fin</th><th class="num">Durée</th><th>Monnaie</th><th>Comptes</th><th>TVA</th><th>Système</th><th>État</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($lignes as $index => $ligne): $dernier = $index === count($lignes) - 1; ?>
            <tr class="<?php echo $ligne['etat'][1] === 'encours' ? 'ligne-encours' : ''; ?>">
              <td><?php echo (int) $ligne['exercice']; ?></td>
              <td><?php echo echapperExo($ligne['libelle']); ?></td>
              <td><?php echo echapperExo(dateExo($ligne['date_debut'])); ?></td>
              <td><?php echo echapperExo(dateExo($ligne['date_fin'])); ?></td>
              <td class="num" title="<?php echo (int) $ligne['duree_jours']; ?> jours"><?php echo (int) $ligne['duree_mois']; ?> mois</td>
              <?php $codeMonnaie = (string) ($ligne['devise'] ?? 'GNF'); $longueurLigne = (int) ($ligne['longueur_comptes'] ?? 8); $tvaLigne = (float) ($ligne['taux_tva'] ?? 18); $systemeLigne = ($ligne['systeme'] ?? 'normal') === 'smt' ? 'smt' : 'normal'; ?>
              <?php if ($ligne['etat'][1] === 'clos'): ?>
                <td title="<?php echo echapperExo($monnaiesDisponibles[$codeMonnaie][0] ?? $codeMonnaie); ?>"><?php echo echapperExo($codeMonnaie); ?></td>
                <td><?php echo $longueurLigne; ?> chiffres</td>
                <td><?php echo echapperExo(tauxTvaFormate($tvaLigne)); ?> %</td>
                <td><?php echo $systemeLigne === 'smt' ? 'SMT' : 'Normal'; ?></td>
              <?php else: ?>
                <td class="exo-reglage">
                  <form method="post" class="exo-reglages" id="reglages-<?php echo (int) $ligne['id']; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo echapperExo($_SESSION['csrf_exercices'] ?? ''); ?>">
                    <input type="hidden" name="action" value="reglages">
                    <input type="hidden" name="id" value="<?php echo (int) $ligne['id']; ?>">
                  </form>
                  <select form="reglages-<?php echo (int) $ligne['id']; ?>" name="devise" aria-label="Monnaie">
                      <?php if (!isset($monnaiesDisponibles[$codeMonnaie])): ?><option value="" selected disabled><?php echo echapperExo($codeMonnaie); ?> (hors SYSCOHADA) — choisissez</option><?php endif; ?>
                      <?php foreach ($monnaiesDisponibles as $code => [$nomMonnaie]): ?>
                        <option value="<?php echo echapperExo($code); ?>" title="<?php echo echapperExo($nomMonnaie); ?>" <?php echo $codeMonnaie === $code ? 'selected' : ''; ?>><?php echo echapperExo($code); ?></option>
                      <?php endforeach; ?>
                    </select>
                </td>
                <td class="exo-reglage"><select form="reglages-<?php echo (int) $ligne['id']; ?>" name="longueur_comptes" aria-label="Longueur des comptes">
                      <?php foreach (monnaieLongueursComptes() as $longueurPossible): ?>
                        <option value="<?php echo $longueurPossible; ?>" <?php echo $longueurLigne === $longueurPossible ? 'selected' : ''; ?>><?php echo $longueurPossible; ?> chiffres</option>
                      <?php endforeach; ?>
                    </select></td>
                <td class="exo-cellule-tva"><input form="reglages-<?php echo (int) $ligne['id']; ?>" type="number" name="taux_tva" min="0" max="100" step="0.01" required aria-label="Taux de TVA (%)" title="Taux de TVA (%)" class="exo-tva" value="<?php echo echapperExo(str_replace(',', '.', tauxTvaFormate($tvaLigne))); ?>"> %</td>
                <td class="exo-reglage"><select form="reglages-<?php echo (int) $ligne['id']; ?>" name="systeme" aria-label="Système comptable">
                      <option value="normal" <?php echo $systemeLigne === 'normal' ? 'selected' : ''; ?>>Normal</option>
                      <option value="smt" <?php echo $systemeLigne === 'smt' ? 'selected' : ''; ?>>SMT</option>
                    </select></td>
              <?php endif; ?>
              <td><span class="etat <?php echo $ligne['etat'][1]; ?>"><?php echo echapperExo($ligne['etat'][0]); ?></span>
                <?php if ($ligne['etat'][1] === 'retard'): ?> <a href="fin_exercice.php">Clôturer</a><?php endif; ?></td>
              <td><div class="exo-actions">
                <?php if ($ligne['etat'][1] !== 'clos'): ?><button class="bouton-outline" type="submit" form="reglages-<?php echo (int) $ligne['id']; ?>">Modifier</button><?php endif; ?>
                <?php if ($dernier && $ligne['etat'][1] !== 'clos'): ?>
                  <form method="post" onsubmit="return confirm('Supprimer l’exercice <?php echo (int) $ligne['exercice']; ?> ? (impossible s’il contient des écritures)');" style="margin:0">
                    <input type="hidden" name="csrf_token" value="<?php echo echapperExo($_SESSION['csrf_exercices'] ?? ''); ?>">
                    <input type="hidden" name="action" value="supprimer">
                    <input type="hidden" name="id" value="<?php echo (int) $ligne['id']; ?>">
                    <button class="bouton-outline" type="submit">Supprimer</button>
                  </form>
                <?php endif; ?>
                </div>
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
<script>
(function () {
  const debut = document.getElementById('date_debut');
  const fin = document.getElementById('date_fin');
  const resume = document.getElementById('resume');
  if (!debut || !fin) return;
  const premier = <?php echo $proposition['premier'] ? 'true' : 'false'; ?>;
  function majFin() {
    // Fin proposée : 31/12 de l'année de début (premier exercice commencé au 2nd semestre : choix possible jusqu'à l'année suivante).
    if (!debut.value) return;
    const annee = parseInt(debut.value.substring(0, 4), 10);
    const mois = parseInt(debut.value.substring(5, 7), 10);
    fin.min = annee + '-12-31';
    fin.max = (premier && mois >= 7 ? annee + 1 : annee) + '-12-31';
    if (fin.value < fin.min || fin.value > fin.max) fin.value = annee + '-12-31';
    resumer();
  }
  const libelle = document.querySelector('#form-exercice [name="libelle"]');
  function resumer() {
    // Le libellé suit l'année de fin (numéro de l'exercice), sauf libellé personnalisé.
    if (libelle && fin.value && (libelle.value.trim() === '' || /^Exercice \d{4}$/.test(libelle.value.trim()))) {
      libelle.value = 'Exercice ' + fin.value.substring(0, 4);
    }
    if (!debut.value || !fin.value) { resume.textContent = ''; return; }
    const d = new Date(debut.value + 'T00:00:00'), f = new Date(fin.value + 'T00:00:00');
    const jours = Math.round((f - d) / 86400000) + 1;
    resume.textContent = jours > 0 ? 'Durée : ' + Math.round(jours / 30.44) + ' mois (' + jours + ' jours).' : '';
  }
  debut.addEventListener('change', majFin);
  fin.addEventListener('change', resumer);
  majFin();
})();
</script>
</body>
</html>
