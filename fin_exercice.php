<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/cloture_journaux_commun.php';

// Clôture d'un exercice : calcule le résultat (classes 6, 7, 8) et génère l'écriture d'à-nouveau
// (classes 1 à 5, compte par compte, avec le résultat reporté au 121 ou au 129).
// Les comptes de gestion ne sont pas soldés par une écriture : les états de l'exercice restent lisibles.

$erreur = '';
$succes = '';
$avertissements = [];
$clotureExistante = null;
$lignesResultat = [];
$lignesOuverture = [];
$resultatNet = 0.0;
$totalOuvertureDebit = 0.0;
$totalOuvertureCredit = 0.0;
$totalChargesResultat = 0.0;
$totalProduitsResultat = 0.0;
$exerciceAnterieurOuvert = null;
$pdo = null;

function echapperCloture($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantCloture($valeur): string
{
    return montantFormate((float) $valeur);
}

function dateNormaliseeCloture(string $date): string
{
    $date = trim($date);
    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y'] as $format) {
        $dateObjet = DateTimeImmutable::createFromFormat('!' . $format, $date);
        $erreurs = DateTimeImmutable::getLastErrors();
        if ($dateObjet && (!$erreurs || ($erreurs['warning_count'] === 0 && $erreurs['error_count'] === 0))
            && $dateObjet->format($format) === $date) {
            return $dateObjet->format('Y-m-d');
        }
    }
    return '';
}

function dateAfficheeCloture(string $date): string
{
    $objet = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $objet ? $objet->format('d/m/Y') : $date;
}

function libelleCompteCloture(PDO $pdo, string $code): string
{
    $stmt = $pdo->prepare('SELECT MAX(TRIM(libelle)) FROM comptes_syscohada8 WHERE TRIM(code) = :code');
    $stmt->execute([':code' => $code]);
    $libelle = trim((string) $stmt->fetchColumn());
    return $libelle !== '' ? $libelle : 'Compte ' . $code;
}

// Écritures prises en compte : datées, hors journaux de clôture et d'à-nouveau de l'exercice suivant.
const FILTRE_JOURNAUX_CLOTURE = "LOWER(TRIM(COALESCE(e.type_journal, ''))) NOT IN ('clôture', 'cloture')";

function chargerCloture(PDO $pdo, string $debutExercice, string $dateCloture, string $dateDebutBilan): array
{
    // 1. Résultat de l'exercice : comptes de classes 6, 7 et 8 entre le 1er janvier et la date de clôture.
    $stmt = $pdo->prepare("SELECT e.compte AS compte,
            COALESCE(NULLIF(MAX(TRIM(e.intitule_compte)), ''), CONCAT('Compte ', e.compte)) AS intitule,
            SUM(e.debit) AS debit, SUM(e.credit) AS credit
        FROM comptes_syscohada8 e
        WHERE e.date IS NOT NULL AND e.date >= :debut AND e.date <= :fin
          AND e.compte <> 0
          AND LEFT(TRIM(CAST(e.compte AS CHAR)), 1) IN ('6', '7', '8')
          AND LOWER(TRIM(COALESCE(e.type_journal, ''))) NOT IN ('clôture', 'cloture', 'à nouveau', 'a nouveau')
        GROUP BY e.compte
        HAVING SUM(e.debit) <> SUM(e.credit)
        ORDER BY e.compte");
    $stmt->execute([':debut' => $debutExercice, ':fin' => $dateCloture]);
    $lignesResultat = [];
    $charges = 0.0;
    $produits = 0.0;
    foreach ($stmt->fetchAll() as $ligne) {
        $solde = (float) $ligne['debit'] - (float) $ligne['credit'];
        $lignesResultat[] = [
            'compte' => $ligne['compte'],
            'intitule' => $ligne['intitule'],
            'debit' => max($solde, 0),
            'credit' => max(-$solde, 0),
        ];
        $charges += max($solde, 0);
        $produits += max(-$solde, 0);
    }
    $resultat = $produits - $charges;

    // 2. Comptes de bilan (classes 1 à 5), compte par compte, tiers compris.
    $sqlBilan = "SELECT e.compte AS compte,
            COALESCE(NULLIF(MAX(TRIM(e.intitule_tiers)), ''), NULLIF(MAX(TRIM(e.intitule_compte)), ''), CONCAT('Compte ', e.compte)) AS intitule,
            NULLIF(MAX(TRIM(COALESCE(e.compte_collectif_tiers, ''))), '') AS collectif,
            NULLIF(MAX(TRIM(COALESCE(e.numero_tiers, ''))), '') AS numero,
            SUM(e.debit) AS debit, SUM(e.credit) AS credit
        FROM comptes_syscohada8 e
        WHERE e.date IS NOT NULL AND e.date <= :fin
          AND e.compte <> 0
          AND LEFT(TRIM(CAST(e.compte AS CHAR)), 1) IN ('1', '2', '3', '4', '5')
          AND " . FILTRE_JOURNAUX_CLOTURE;
    $params = [':fin' => $dateCloture];
    if ($dateDebutBilan !== '') {
        // L'exercice précédent est clôturé : on repart de son à-nouveau (daté dans l'exercice).
        $sqlBilan .= ' AND e.date >= :debut';
        $params[':debut'] = $dateDebutBilan;
    }
    $sqlBilan .= ' GROUP BY e.compte HAVING SUM(e.debit) <> SUM(e.credit) ORDER BY e.compte';
    $stmt = $pdo->prepare($sqlBilan);
    $stmt->execute($params);
    $ouverture = [];
    foreach ($stmt->fetchAll() as $ligne) {
        $solde = (float) $ligne['debit'] - (float) $ligne['credit'];
        $ouverture[$ligne['compte']] = [
            'compte' => $ligne['compte'],
            'intitule' => $ligne['intitule'],
            'collectif' => $ligne['collectif'],
            'numero' => $ligne['numero'],
            'debit' => max($solde, 0),
            'credit' => max(-$solde, 0),
        ];
    }

    // 3. Report du résultat : bénéfice au crédit du 121, perte au débit du 129.
    if (abs($resultat) > 0.00001) {
        $compteReport = $resultat > 0 ? '121' : '129';
        if (!isset($ouverture[$compteReport])) {
            $ouverture[$compteReport] = [
                'compte' => $compteReport,
                'intitule' => libelleCompteCloture($pdo, $compteReport),
                'collectif' => null,
                'numero' => null,
                'debit' => 0.0,
                'credit' => 0.0,
            ];
        }
        $solde = $ouverture[$compteReport]['debit'] - $ouverture[$compteReport]['credit'] - $resultat;
        $ouverture[$compteReport]['debit'] = max($solde, 0);
        $ouverture[$compteReport]['credit'] = max(-$solde, 0);
        if ($solde == 0.0) {
            unset($ouverture[$compteReport]);
        }
    }
    ksort($ouverture, SORT_STRING);
    $ouverture = array_values($ouverture);

    return [
        'resultat' => $resultat,
        'charges' => $charges,
        'produits' => $produits,
        'lignes_resultat' => $lignesResultat,
        'lignes_ouverture' => $ouverture,
        'debit_ouverture' => array_sum(array_column($ouverture, 'debit')),
        'credit_ouverture' => array_sum(array_column($ouverture, 'credit')),
    ];
}

function installerProtectionsCloture(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS exercices_comptables (
        exercice SMALLINT UNSIGNED NOT NULL,
        date_cloture DATE NOT NULL,
        date_ouverture DATE NOT NULL,
        resultat_net DECIMAL(15,2) NOT NULL DEFAULT 0,
        piece_cloture INT NULL,
        piece_ouverture INT NOT NULL,
        utilisateur_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (exercice),
        UNIQUE KEY uq_exercice_piece_cloture (piece_cloture),
        UNIQUE KEY uq_exercice_piece_ouverture (piece_ouverture)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS journal_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        evenement VARCHAR(100) NOT NULL,
        utilisateur_id BIGINT UNSIGNED NULL,
        utilisateur_nom VARCHAR(150) NULL,
        exercice INT NULL,
        piece INT NULL,
        ancien_type VARCHAR(100) NULL,
        ancien_compte VARCHAR(100) NULL,
        detail TEXT NULL,
        adresse_ip VARCHAR(45) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_audit_evenement_date (evenement, created_at),
        KEY idx_audit_exercice (exercice)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Déclencheurs de protection : créés une seule fois (et non plus à chaque affichage de la page).
    $existants = $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
    $condition = "EXISTS (SELECT 1 FROM exercices_comptables WHERE piece_cloture = OLD.piece OR piece_ouverture = OLD.piece)
                OR LOWER(TRIM(OLD.type_journal)) IN ('clôture', 'cloture', 'à nouveau', 'a nouveau')";
    $declencheurs = [
        'proteger_suppression_exercice_cloture' => "CREATE TRIGGER proteger_suppression_exercice_cloture
            BEFORE DELETE ON exercices_comptables FOR EACH ROW
            BEGIN
                INSERT INTO journal_audit (evenement, exercice, piece, detail)
                VALUES ('TENTATIVE_SUPPRESSION_EXERCICE_CLOTURE', OLD.exercice, OLD.piece_ouverture, 'Suppression de clôture bloquée par un déclencheur de protection');
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les exercices clôturés ne peuvent pas être supprimés.';
            END",
        'proteger_ecriture_cloture_update' => "CREATE TRIGGER proteger_ecriture_cloture_update
            BEFORE UPDATE ON comptes_syscohada8 FOR EACH ROW
            BEGIN
                IF $condition THEN
                    INSERT INTO journal_audit (evenement, piece, ancien_type, ancien_compte, detail)
                    VALUES ('TENTATIVE_MODIFICATION_ECRITURE_CLOTURE', OLD.piece, OLD.type_journal, OLD.compte, 'Modification directe bloquée par un déclencheur de protection');
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les écritures de clôture et à-nouveau sont immuables.';
                END IF;
            END",
        'proteger_ecriture_cloture_delete' => "CREATE TRIGGER proteger_ecriture_cloture_delete
            BEFORE DELETE ON comptes_syscohada8 FOR EACH ROW
            BEGIN
                IF $condition THEN
                    INSERT INTO journal_audit (evenement, piece, ancien_type, ancien_compte, detail)
                    VALUES ('TENTATIVE_SUPPRESSION_ECRITURE_CLOTURE', OLD.piece, OLD.type_journal, OLD.compte, 'Suppression directe bloquée par un déclencheur de protection');
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les écritures de clôture et à-nouveau sont immuables.';
                END IF;
            END",
    ];
    foreach ($declencheurs as $nom => $sql) {
        if (!in_array($nom, $existants, true)) {
            $pdo->exec($sql);
        }
    }
}

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    installerProtectionsCloture($pdo);

    $exercicesClotures = array_map('intval', $pdo->query('SELECT exercice FROM exercices_comptables ORDER BY exercice')->fetchAll(PDO::FETCH_COLUMN));
    $anneesAvecEcritures = array_map('intval', $pdo->query("SELECT DISTINCT YEAR(date) FROM comptes_syscohada8
        WHERE date IS NOT NULL AND compte <> 0 AND (debit <> 0 OR credit <> 0)
          AND LOWER(TRIM(COALESCE(type_journal, ''))) NOT IN ('à nouveau', 'a nouveau', 'clôture', 'cloture')
        ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
    $anneesOuvertes = array_values(array_diff($anneesAvecEcritures, $exercicesClotures));

    // Exercice proposé par défaut : le plus ancien exercice non clôturé qui contient des écritures.
    // (à défaut : l'exercice qui suit le dernier exercice clôturé, sinon l'année en cours).
    // Périodes définies dans « Créer un exercice » (sinon : année civile).
    $periodes = [];
    $tablePeriodes = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercices_periodes'")->fetchColumn();
    if ($tablePeriodes > 0) {
        foreach ($pdo->query('SELECT exercice, date_debut, date_fin FROM exercices_periodes ORDER BY date_debut')->fetchAll() as $periode) {
            $periodes[(int) $periode['exercice']] = $periode;
        }
    }
    $periodesOuvertes = array_values(array_diff(array_keys($periodes), $exercicesClotures));

    // Exercice proposé par défaut : le premier exercice défini non clôturé ; à défaut le plus ancien
    // non clôturé qui contient des écritures, l'exercice qui suit le dernier clôturé, ou l'année en cours.
    $anneeParDefaut = $periodesOuvertes[0] ?? $anneesOuvertes[0] ?? ($exercicesClotures ? max($exercicesClotures) + 1 : (int) date('Y'));
    $annee = (int) ($_POST['exercice'] ?? $_GET['exercice'] ?? $anneeParDefaut);
    if ($annee < 1900 || $annee > 2200) {
        $annee = $anneeParDefaut;
    }
    $debutExercice = (string) ($periodes[$annee]['date_debut'] ?? sprintf('%04d-01-01', $annee));
    $finExercice = (string) ($periodes[$annee]['date_fin'] ?? sprintf('%04d-12-31', $annee));
    $lendemainFin = (new DateTimeImmutable($finExercice))->modify('+1 day')->format('Y-m-d');

    $dateCloture = dateNormaliseeCloture((string) ($_POST['date_cloture'] ?? $_GET['date_cloture'] ?? ''));
    if ($dateCloture === '' || $dateCloture < $debutExercice || $dateCloture > $finExercice) {
        if (isset($_POST['date_cloture']) || isset($_GET['date_cloture'])) {
            $avertissements[] = 'La date de clôture doit appartenir à l’exercice ' . $annee . ' (du ' . dateAfficheeCloture($debutExercice)
                . ' au ' . dateAfficheeCloture($finExercice) . ') : le ' . dateAfficheeCloture($finExercice) . ' a été retenu.';
        }
        $dateCloture = $finExercice;
    }
    $dateOuverture = dateNormaliseeCloture((string) ($_POST['date_ouverture'] ?? $_GET['date_ouverture'] ?? ''));
    if ($dateOuverture === '' || $dateOuverture < $lendemainFin || (int) substr($dateOuverture, 0, 4) !== (int) substr($lendemainFin, 0, 4)) {
        if (isset($_POST['date_ouverture']) || isset($_GET['date_ouverture'])) {
            $avertissements[] = 'La date d’à-nouveau doit appartenir à l’exercice suivant : le ' . dateAfficheeCloture($lendemainFin) . ' a été retenu.';
        }
        $dateOuverture = $lendemainFin;
    }

    $verifierCloture = $pdo->prepare('SELECT * FROM exercices_comptables WHERE exercice = :exercice LIMIT 1');
    $verifierCloture->execute([':exercice' => $annee]);
    $clotureExistante = $verifierCloture->fetch() ?: null;

    // Un exercice antérieur qui contient des écritures doit être clôturé d'abord :
    // écritures datées avant le début de l'exercice et après la dernière clôture antérieure.
    $stmt = $pdo->prepare('SELECT MAX(date_cloture) FROM exercices_comptables WHERE exercice < :annee');
    $stmt->execute([':annee' => $annee]);
    $derniereClotureAnterieure = (string) ($stmt->fetchColumn() ?: '1000-01-01');
    $stmt = $pdo->prepare("SELECT MIN(date) FROM comptes_syscohada8
        WHERE date IS NOT NULL AND date < :debut AND date > :cloture AND compte <> 0 AND (debit <> 0 OR credit <> 0)
          AND LOWER(TRIM(COALESCE(type_journal, ''))) NOT IN ('à nouveau', 'a nouveau', 'clôture', 'cloture')");
    $stmt->execute([':debut' => $debutExercice, ':cloture' => $derniereClotureAnterieure]);
    $premiereEcritureOuverte = $stmt->fetchColumn();
    if ($premiereEcritureOuverte) {
        $exerciceAnterieurOuvert = (int) substr((string) $premiereEcritureOuverte, 0, 4);
        foreach ($periodes as $numero => $periode) {
            if ($premiereEcritureOuverte >= $periode['date_debut'] && $premiereEcritureOuverte <= $periode['date_fin']) {
                $exerciceAnterieurOuvert = $numero;
            }
        }
    }
    // Si l'exercice précédent est clôturé, le bilan repart de son à-nouveau.
    $dateDebutBilan = $derniereClotureAnterieure !== '1000-01-01' ? $debutExercice : '';

    if ($clotureExistante) {
        $dateCloture = (string) $clotureExistante['date_cloture'];
        $dateOuverture = (string) $clotureExistante['date_ouverture'];
    }
    $resume = chargerCloture($pdo, $debutExercice, $dateCloture, $dateDebutBilan);
    $lignesResultat = $resume['lignes_resultat'];
    $totalChargesResultat = $resume['charges'];
    $totalProduitsResultat = $resume['produits'];
    $resultatNet = $resume['resultat'];
    $lignesOuverture = $resume['lignes_ouverture'];
    $totalOuvertureDebit = $resume['debit_ouverture'];
    $totalOuvertureCredit = $resume['credit_ouverture'];

    if ($clotureExistante) {
        // Exercice clôturé : on montre l'à-nouveau réellement comptabilisé.
        $resultatNet = (float) $clotureExistante['resultat_net'];
        $stmt = $pdo->prepare("SELECT TRIM(CAST(compte AS CHAR)) AS compte, intitule_compte AS intitule, debit, credit
            FROM comptes_syscohada8 WHERE piece = :piece ORDER BY TRIM(CAST(compte AS CHAR)), id");
        $stmt->execute([':piece' => (int) $clotureExistante['piece_ouverture']]);
        $lignesOuverture = $stmt->fetchAll();
        $totalOuvertureDebit = array_sum(array_column($lignesOuverture, 'debit'));
        $totalOuvertureCredit = array_sum(array_column($lignesOuverture, 'credit'));
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM comptes_syscohada8 e
            WHERE e.date > :cloture AND e.date <= :fin AND e.compte <> 0 AND " . FILTRE_JOURNAUX_CLOTURE);
        $stmt->execute([':cloture' => $dateCloture, ':fin' => $finExercice]);
        $horsPeriode = (int) $stmt->fetchColumn();
        if ($horsPeriode > 0) {
            $avertissements[] = $horsPeriode . ' écriture(s) de ' . $annee . ' sont datées après le ' . dateAfficheeCloture($dateCloture)
                . ' : elles ne sont pas reprises dans cette clôture.';
        }
    }

    $ecrituresEquilibrees = count($lignesOuverture) >= 2 && abs($totalOuvertureDebit - $totalOuvertureCredit) < 0.5;

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cloturer') {
        $csrf = $_POST['csrf_token'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf_cloture'] ?? '', $csrf)) {
            throw new RuntimeException('La session du formulaire a expiré. Rechargez la page.');
        }
        if ($clotureExistante) {
            throw new RuntimeException('Cet exercice est déjà clôturé. Aucune écriture supplémentaire n’a été créée.');
        }
        if ($exerciceAnterieurOuvert !== null) {
            throw new RuntimeException('Clôturez d’abord l’exercice ' . $exerciceAnterieurOuvert . ', qui contient encore des écritures.');
        }
        // Une année non définie (année civile) ne doit pas chevaucher un exercice défini dans « Créer un exercice ».
        if (!isset($periodes[$annee])) {
            foreach ($periodes as $numero => $periode) {
                if ($periode['date_debut'] <= $finExercice && $periode['date_fin'] >= $debutExercice) {
                    throw new RuntimeException('L’année ' . $annee . ' chevauche l’exercice ' . $numero . ' (du '
                        . dateAfficheeCloture((string) $periode['date_debut']) . ' au ' . dateAfficheeCloture((string) $periode['date_fin'])
                        . ') : clôturez l’exercice ' . $numero . '.');
                }
            }
        }
        if (!$ecrituresEquilibrees) {
            throw new RuntimeException('Clôture impossible : l’à-nouveau n’est pas équilibré. Vérifiez que toutes les pièces de l’exercice sont équilibrées.');
        }

        $refusCloture = refusAjoutJournal($pdo, 'À nouveau', $dateOuverture);
        if ($refusCloture !== '') {
            throw new RuntimeException($refusCloture);
        }
        assurerCompteurPieces($pdo);
        $pdo->beginTransaction();
        try {
            $verrou = $pdo->prepare('SELECT exercice FROM exercices_comptables WHERE exercice = :exercice FOR UPDATE');
            $verrou->execute([':exercice' => $annee]);
            if ($verrou->fetchColumn()) {
                throw new RuntimeException('Cet exercice vient d’être clôturé par une autre session.');
            }
            $pieceOuverture = prochainNumeroPiece($pdo);
            $moisOuverture = (int) substr($dateOuverture, 5, 2);

            $insertOuverture = $pdo->prepare("INSERT INTO comptes_syscohada8
                (date, compte, libelle_piece, piece, intitule_compte, debit, credit, type_journal, code_journal, annee, mois,
                 compte_collectif_tiers, numero_tiers)
                VALUES (:date, :compte, :libelle, :piece, :intitule, :debit, :credit, 'À nouveau', 'AN', :annee, :mois,
                 :collectif, :numero)");
            foreach ($lignesOuverture as $ligne) {
                $debit = montantArrondi((float) $ligne['debit']);
                $credit = montantArrondi((float) $ligne['credit']);
                if ($debit == 0 && $credit == 0) {
                    continue;
                }
                $insertOuverture->execute([
                    ':date' => $dateOuverture,
                    ':compte' => (int) $ligne['compte'],
                    ':libelle' => 'À nouveau de l’exercice ' . $annee,
                    ':piece' => $pieceOuverture,
                    ':intitule' => mb_substr((string) $ligne['intitule'], 0, 255),
                    ':debit' => $debit,
                    ':credit' => $credit,
                    ':annee' => $annee + 1,
                    ':mois' => $moisOuverture,
                    ':collectif' => $ligne['collectif'] ?? null,
                    ':numero' => $ligne['numero'] ?? null,
                ]);
            }

            $insertControle = $pdo->prepare('INSERT INTO exercices_comptables
                (exercice, date_cloture, date_ouverture, resultat_net, piece_cloture, piece_ouverture, utilisateur_id)
                VALUES (:exercice, :date_cloture, :date_ouverture, :resultat, NULL, :piece_ouverture, :utilisateur)');
            $insertControle->execute([
                ':exercice' => $annee,
                ':date_cloture' => $dateCloture,
                ':date_ouverture' => $dateOuverture,
                ':resultat' => number_format($resultatNet, 2, '.', ''),
                ':piece_ouverture' => $pieceOuverture,
                ':utilisateur' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null,
            ]);

            $insertAudit = $pdo->prepare('INSERT INTO journal_audit
                (evenement, utilisateur_id, utilisateur_nom, exercice, piece, detail, adresse_ip)
                VALUES (:evenement, :utilisateur_id, :utilisateur_nom, :exercice, :piece, :detail, :adresse_ip)');
            $insertAudit->execute([
                ':evenement' => 'CLOTURE_EXERCICE',
                ':utilisateur_id' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null,
                ':utilisateur_nom' => (string) ($_SESSION['utilisateur_nom'] ?? ''),
                ':exercice' => $annee,
                ':piece' => $pieceOuverture,
                ':detail' => 'Clôture au ' . $dateCloture . ', à-nouveau du ' . $dateOuverture . ' (pièce ' . $pieceOuverture
                    . '), résultat ' . montantFormate($resultatNet),
                ':adresse_ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        $_SESSION['flash_cloture'] = 'Exercice ' . $annee . ' clôturé. À-nouveau comptabilisé au ' . dateAfficheeCloture($dateOuverture)
            . ' (pièce ' . $pieceOuverture . ').';
        // Archive définitive de l'exercice (conservation 10 ans). Un échec ne remet pas la clôture en cause :
        // l'archive peut être créée ensuite depuis « Archives des exercices ».
        try {
            require_once __DIR__ . '/archives_lib.php';
            $_SESSION['flash_cloture'] .= ' ' . archiveCreer($pdo, $annee);
        } catch (Throwable $exceptionArchive) {
            error_log('Archive de l’exercice ' . $annee . ' : ' . $exceptionArchive->getMessage());
            $_SESSION['flash_cloture'] .= ' L’archive n’a pas pu être créée : créez-la depuis Édition → Archives des exercices.';
        }
        header('Location: fin_exercice.php?exercice=' . $annee, true, 303);
        exit;
    }
} catch (Throwable $exception) {
    // PDOException hérite de RuntimeException : on ne montre jamais un message SQL brut.
    $messageMetier = $exception instanceof RuntimeException && !($exception instanceof PDOException);
    if (!$messageMetier) {
        error_log('Fin d’exercice : ' . $exception->getMessage());
    }
    $erreur = $messageMetier
        ? $exception->getMessage()
        : 'Impossible de préparer la clôture. Vérifiez la connexion à la base et la table comptes_syscohada8.';
}

if (!empty($_SESSION['flash_cloture'])) {
    $succes = (string) $_SESSION['flash_cloture'];
    unset($_SESSION['flash_cloture']);
}
if (!isset($_SESSION['csrf_cloture'])) {
    $_SESSION['csrf_cloture'] = bin2hex(random_bytes(32));
}
$annee = $annee ?? (int) date('Y');
$dateCloture = $dateCloture ?? sprintf('%04d-12-31', $annee);
$periodes = $periodes ?? [];
$debutExercice = $debutExercice ?? sprintf('%04d-01-01', $annee);
$finExercice = $finExercice ?? sprintf('%04d-12-31', $annee);
$lendemainFin = $lendemainFin ?? sprintf('%04d-01-01', $annee + 1);
$dateOuverture = $dateOuverture ?? sprintf('%04d-01-01', $annee + 1);
$ecrituresEquilibrees = $ecrituresEquilibrees ?? false;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Clôture et à-nouveau | SYSCOHADA</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin:0; background:#e1e1e1; color:#222; font-family:Arial,sans-serif; }
        .java1 { min-height:100vh; height:auto; background:#e1e1e1; }
        .close-wrap { width:min(1250px,calc(100% - 32px)); margin:28px auto 56px; }
        .close-card { margin-bottom:20px; padding:22px; border:1px solid #c9c9c9; border-radius:7px; background:#f8f8f8; box-shadow:0 3px 10px #00000012; }
        .close-card h1,.close-card h2 { margin:0 0 10px; color:#333; }
        .close-card h2 { font-size:19px; }
        .close-card p { color:#555; line-height:1.55; }
        .close-form { display:flex; flex-wrap:wrap; align-items:end; gap:12px; margin:18px 0; }
        .close-form label { display:grid; gap:5px; color:#444; font-weight:600; }
        .close-form input { min-height:36px; padding:6px 10px; border:1px solid #aaa; border-radius:4px; font:inherit; }
        .close-form button,.close-confirm { min-height:38px; padding:7px 14px; border:0; border-radius:4px; background:#686868; color:#fff; font:inherit; font-weight:600; cursor:pointer; }
        .close-confirm { background:#f28c1b; border:1px solid #d9690b; }
        .close-confirm:hover { background:#d9690b; }
        .close-alert { margin:12px 0; padding:11px 13px; border:1px solid #d8b1b1; border-radius:5px; background:#f8eaea; color:#702020; }
        .close-warn { margin:12px 0; padding:11px 13px; border:1px solid #e3c98f; border-radius:5px; background:#fdf5e4; color:#6b4b07; }
        .close-success { margin:12px 0; padding:11px 13px; border:1px solid #a8c9ad; border-radius:5px; background:#edf7ee; color:#245c2d; }
        .close-verdict { display:flex; flex-wrap:wrap; align-items:baseline; gap:6px 16px; margin:12px 0 16px; padding:16px 18px; border:1px solid #d4d4d4; border-left-width:6px; border-radius:6px; background:#fff; }
        .close-verdict span { font-size:15px; font-weight:700; color:#444; text-transform:uppercase; letter-spacing:.03em; }
        .close-verdict strong { font-size:28px; }
        .close-verdict small { color:#666; }
        .close-verdict.perte { border-left-color:#b23b3b; background:#fbf0f0; }
        .close-verdict.perte strong { color:#9b2c2c; }
        .close-verdict.benefice { border-left-color:#3c8a48; background:#eff8f0; }
        .close-verdict.benefice strong { color:#245c2d; }
        .close-deux { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; align-items:start; }
        .close-deux .close-table td:nth-child(2) { white-space:normal; }
        .close-table tr.ligne-resultat td { font-weight:700; }
        .close-table tr.ligne-resultat.perte td { color:#9b2c2c; background:#fbf0f0; }
        .close-table tr.ligne-resultat.benefice td { color:#245c2d; background:#eff8f0; }
        @media(max-width:900px) { .close-deux { grid-template-columns:1fr; } }
        .close-table-wrap { overflow-x:auto; margin:14px 0; }
        .close-table { width:100%; border-collapse:collapse; background:#fff; }
        .close-table th,.close-table td { padding:8px 10px; border:1px solid #d4d4d4; text-align:left; white-space:nowrap; }
        .close-table th { background:#d8d8d8; }
        .close-table .num { text-align:right; }
        .close-table tfoot { font-weight:bold; background:#eee; }
        .close-status { display:inline-block; padding:5px 9px; border-radius:14px; background:#e7e7e7; color:#444; font-weight:600; }
        .close-muted { color:#777; font-size:13px; }
        @media(max-width:700px) { .close-wrap { width:calc(100% - 20px); margin-top:16px; } .close-card { padding:15px; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <div class="oiseau6">Clôture et à-nouveau</div>
    <main class="close-wrap">
        <section class="close-card">
            <h1>Clôturer l’exercice et créer l’à-nouveau</h1>
            <p>La clôture calcule le résultat de l’exercice (classes 6, 7 et 8) et génère l’écriture d’à-nouveau (journal AN) : les soldes des comptes de bilan (classes 1 à 5) sont repris compte par compte, tiers compris, et le résultat est reporté au crédit du 121 (bénéfice) ou au débit du 129 (perte). Une fois clôturé, l’exercice n’accepte plus de saisie et l’à-nouveau ne peut plus être modifié.</p>
            <form class="close-form" method="get" action="fin_exercice.php">
                <label>Exercice à clôturer
                    <input type="number" name="exercice" min="1900" max="2200" value="<?php echo (int) $annee; ?>" required>
                </label>
                <label>Date de clôture
                    <input type="date" name="date_cloture" value="<?php echo echapperCloture($dateCloture); ?>" min="<?php echo echapperCloture($debutExercice); ?>" max="<?php echo echapperCloture($finExercice); ?>" required>
                </label>
                <label>Date de l’à-nouveau
                    <input type="date" name="date_ouverture" value="<?php echo echapperCloture($dateOuverture); ?>" min="<?php echo echapperCloture($lendemainFin); ?>" max="<?php echo (int) substr($lendemainFin, 0, 4); ?>-12-31" required>
                </label>
                <button type="submit">Prévisualiser</button>
            </form>
            <script>
            (function () {
                // Changer l'exercice recale les dates : clôture au 31/12, à-nouveau au 01/01 suivant.
                var PERIODES = <?php echo json_encode(array_map(static fn($p) => [$p['date_debut'], $p['date_fin']], $periodes), JSON_FORCE_OBJECT); ?>;
                var formulaire = document.querySelector('.close-form');
                var exercice = formulaire.querySelector('[name="exercice"]');
                exercice.addEventListener('change', function () {
                    var annee = parseInt(exercice.value, 10);
                    if (annee >= 1900 && annee <= 2200) {
                        var cloture = formulaire.querySelector('[name="date_cloture"]');
                        var ouverture = formulaire.querySelector('[name="date_ouverture"]');
                        // Période définie dans « Créer un exercice », sinon année civile.
                        var periode = PERIODES[annee] || [annee + '-01-01', annee + '-12-31'];
                        var fin = new Date(periode[1] + 'T00:00:00');
                        fin.setDate(fin.getDate() + 1);
                        var lendemain = fin.getFullYear() + '-' + String(fin.getMonth() + 1).padStart(2, '0') + '-' + String(fin.getDate()).padStart(2, '0');
                        cloture.min = periode[0]; cloture.max = periode[1]; cloture.value = periode[1];
                        ouverture.min = lendemain; ouverture.max = fin.getFullYear() + '-12-31'; ouverture.value = lendemain;
                    }
                });
            })();
            </script>
            <?php if ($erreur !== ''): ?><div class="close-alert" role="alert"><?php echo echapperCloture($erreur); ?></div><?php endif; ?>
            <?php if ($succes !== ''): ?><div class="close-success" role="status"><?php echo echapperCloture($succes); ?></div><?php endif; ?>
            <?php foreach ($avertissements as $avertissement): ?><div class="close-warn"><?php echo echapperCloture($avertissement); ?></div><?php endforeach; ?>
            <?php if ($clotureExistante): ?>
                <p><span class="close-status">Exercice <?php echo (int) $clotureExistante['exercice']; ?> clôturé au <?php echo echapperCloture(dateAfficheeCloture((string) $clotureExistante['date_cloture'])); ?></span></p>
            <?php elseif ($exerciceAnterieurOuvert !== null): ?>
                <div class="close-warn">L’exercice <?php echo (int) $exerciceAnterieurOuvert; ?> contient des écritures et n’est pas clôturé : clôturez-le d’abord.</div>
            <?php endif; ?>
        </section>

        <?php if ($erreur === '' || $lignesResultat || $lignesOuverture): ?>
        <?php
        // Compte de résultat : charges à gauche, produits à droite, le résultat équilibre les deux colonnes.
        $charges = array_values(array_filter($lignesResultat, static fn($l) => $l['debit'] > 0));
        $produits = array_values(array_filter($lignesResultat, static fn($l) => $l['credit'] > 0));
        $totalCompteResultat = max($totalChargesResultat, $totalProduitsResultat);

        // Bilan d'ouverture : classe 1 au passif, classes 2 et 3 à l'actif (montants signés),
        // classes 4 et 5 selon le sens du solde (débiteur à l'actif, créditeur au passif).
        $actif = [];
        $passif = [];
        foreach ($lignesOuverture as $ligne) {
            $solde = (float) $ligne['debit'] - (float) $ligne['credit'];
            $classe = substr(trim((string) $ligne['compte']), 0, 1);
            $poste = ['compte' => $ligne['compte'], 'intitule' => $ligne['intitule']];
            if ($classe === '1') {
                $passif[] = $poste + ['montant' => -$solde];
            } elseif ($classe === '2' || $classe === '3') {
                $actif[] = $poste + ['montant' => $solde];
            } elseif ($solde >= 0) {
                $actif[] = $poste + ['montant' => $solde];
            } else {
                $passif[] = $poste + ['montant' => -$solde];
            }
        }
        $totalActif = array_sum(array_column($actif, 'montant'));
        $totalPassif = array_sum(array_column($passif, 'montant'));
        $montantSigne = static fn(float $m): string => $m < 0 ? '- ' . montantCloture(abs($m)) : montantCloture($m);
        ?>
        <section class="close-card">
            <h2>Compte de résultat de l’exercice <?php echo (int) $annee; ?></h2>
            <div class="close-verdict <?php echo $resultatNet < 0 ? 'perte' : ($resultatNet > 0 ? 'benefice' : ''); ?>">
                <span><?php echo $resultatNet > 0 ? 'Gain (bénéfice)' : ($resultatNet < 0 ? 'Perte' : 'Résultat nul'); ?></span>
                <strong><?php echo montantCloture(abs($resultatNet)); ?></strong>
                <small>Produits <?php echo montantCloture($totalProduitsResultat); ?> − Charges <?php echo montantCloture($totalChargesResultat); ?></small>
            </div>
            <?php if ($lignesResultat): ?>
            <div class="close-deux">
                <div class="close-table-wrap"><table class="close-table">
                    <thead><tr><th colspan="3">Charges</th></tr><tr><th>Compte</th><th>Intitulé</th><th class="num">Montant</th></tr></thead>
                    <tbody>
                        <?php foreach ($charges as $ligne): ?><tr><td><?php echo echapperCloture($ligne['compte']); ?></td><td><?php echo echapperCloture($ligne['intitule']); ?></td><td class="num"><?php echo montantCloture($ligne['debit']); ?></td></tr><?php endforeach; ?>
                        <?php if ($resultatNet > 0): ?><tr class="ligne-resultat benefice"><td>121</td><td>Bénéfice de l’exercice</td><td class="num"><?php echo montantCloture($resultatNet); ?></td></tr><?php endif; ?>
                    </tbody>
                    <tfoot><tr><td colspan="2">Total</td><td class="num"><?php echo montantCloture($totalCompteResultat); ?></td></tr></tfoot>
                </table></div>
                <div class="close-table-wrap"><table class="close-table">
                    <thead><tr><th colspan="3">Produits</th></tr><tr><th>Compte</th><th>Intitulé</th><th class="num">Montant</th></tr></thead>
                    <tbody>
                        <?php foreach ($produits as $ligne): ?><tr><td><?php echo echapperCloture($ligne['compte']); ?></td><td><?php echo echapperCloture($ligne['intitule']); ?></td><td class="num"><?php echo montantCloture($ligne['credit']); ?></td></tr><?php endforeach; ?>
                        <?php if ($resultatNet < 0): ?><tr class="ligne-resultat perte"><td>129</td><td>Perte de l’exercice</td><td class="num"><?php echo montantCloture(abs($resultatNet)); ?></td></tr><?php endif; ?>
                    </tbody>
                    <tfoot><tr><td colspan="2">Total</td><td class="num"><?php echo montantCloture($totalCompteResultat); ?></td></tr></tfoot>
                </table></div>
            </div>
            <?php else: ?>
                <p class="close-muted">Aucun compte de charges ou de produits mouvementé sur la période.</p>
            <?php endif; ?>
        </section>

        <section class="close-card">
            <h2><?php echo $clotureExistante ? 'Bilan d’ouverture comptabilisé' : 'Bilan d’ouverture (à-nouveau)'; ?> au <?php echo echapperCloture(dateAfficheeCloture($dateOuverture)); ?> — journal AN<?php echo $clotureExistante ? ' (pièce ' . (int) $clotureExistante['piece_ouverture'] . ')' : ''; ?></h2>
            <div class="close-deux">
                <div class="close-table-wrap"><table class="close-table">
                    <thead><tr><th colspan="3">Actif</th></tr><tr><th>Compte</th><th>Intitulé</th><th class="num">Montant</th></tr></thead>
                    <tbody><?php foreach ($actif as $poste): ?><tr><td><?php echo echapperCloture($poste['compte']); ?></td><td><?php echo echapperCloture($poste['intitule']); ?></td><td class="num"><?php echo $montantSigne($poste['montant']); ?></td></tr><?php endforeach; ?></tbody>
                    <tfoot><tr><td colspan="2">Total actif</td><td class="num"><?php echo $montantSigne($totalActif); ?></td></tr></tfoot>
                </table></div>
                <div class="close-table-wrap"><table class="close-table">
                    <thead><tr><th colspan="3">Passif</th></tr><tr><th>Compte</th><th>Intitulé</th><th class="num">Montant</th></tr></thead>
                    <tbody><?php foreach ($passif as $poste): ?><tr class="<?php echo in_array(substr((string) $poste['compte'], 0, 3), ['121', '129'], true) ? 'ligne-resultat ' . ($poste['montant'] < 0 ? 'perte' : 'benefice') : ''; ?>"><td><?php echo echapperCloture($poste['compte']); ?></td><td><?php echo echapperCloture($poste['intitule']); ?></td><td class="num"><?php echo $montantSigne($poste['montant']); ?></td></tr><?php endforeach; ?></tbody>
                    <tfoot><tr><td colspan="2">Total passif</td><td class="num"><?php echo $montantSigne($totalPassif); ?></td></tr></tfoot>
                </table></div>
            </div>
            <p class="close-muted">La perte figure au passif en négatif (compte 129), le bénéfice en positif (compte 121).</p>
            <?php if (!$clotureExistante): ?>
                <?php if (!$ecrituresEquilibrees): ?>
                    <div class="close-alert">L’à-nouveau n’est pas équilibré (écart de <?php echo montantCloture(abs($totalOuvertureDebit - $totalOuvertureCredit)); ?>) : vérifiez que toutes les pièces de l’exercice sont équilibrées. Aucune clôture ne peut être enregistrée.</div>
                <?php elseif ($exerciceAnterieurOuvert === null): ?>
                    <form method="post" action="fin_exercice.php" onsubmit="return confirm('Confirmer la clôture irréversible de l’exercice <?php echo (int) $annee; ?> et la création de l’à-nouveau ?');">
                        <input type="hidden" name="csrf_token" value="<?php echo echapperCloture($_SESSION['csrf_cloture'] ?? ''); ?>">
                        <input type="hidden" name="action" value="cloturer">
                        <input type="hidden" name="exercice" value="<?php echo (int) $annee; ?>">
                        <input type="hidden" name="date_cloture" value="<?php echo echapperCloture($dateCloture); ?>">
                        <input type="hidden" name="date_ouverture" value="<?php echo echapperCloture($dateOuverture); ?>">
                        <button class="close-confirm" type="submit">Comptabiliser la clôture et l’à-nouveau</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </main>
</div>
</body>
</html>
