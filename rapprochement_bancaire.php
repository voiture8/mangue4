<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/tresorerie_commun.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

// Rapprochement bancaire : pointage des écritures d'un compte de banque (52, 53, 56) avec le relevé de la banque.
// Solde bancaire théorique = solde comptable − débits non pointés + crédits non pointés.
// Le rapprochement ne peut être validé que si ce solde théorique est égal au solde du relevé.
// Aucune écriture comptable n'est créée ni modifiée par cette page.

function rapproRediriger(string $compte, string $succes, string $erreur): void
{
    $_SESSION['rappro_flash'] = ['succes' => $succes, 'erreur' => $erreur];
    $parametres = $compte !== '' ? '?' . http_build_query(['compte' => $compte]) : '';
    header('Location: rapprochement_bancaire.php' . $parametres, true, 303);
    exit;
}

function rapproCompteValide(string $compte): bool
{
    return ctype_digit($compte) && strlen($compte) >= 2 && strlen($compte) <= 12
        && in_array(substr($compte, 0, 2), TRESO_COMPTES_BANCAIRES, true);
}

// Montant saisi dans la monnaie de l'exercice (négatif accepté pour un découvert), sinon null.
function rapproMontantSaisi(string $texte): ?float
{
    return montantSaisi($texte);
}

function rapproCharger(PDO $pdo, int $id): ?array
{
    $requete = $pdo->prepare('SELECT * FROM rapprochements_bancaires WHERE id = :id');
    $requete->execute([':id' => $id]);
    return $requete->fetch() ?: null;
}

function rapproEnCours(PDO $pdo, string $compte): ?array
{
    $requete = $pdo->prepare("SELECT * FROM rapprochements_bancaires WHERE compte = :compte AND statut = 'en_cours' ORDER BY id LIMIT 1");
    $requete->execute([':compte' => $compte]);
    return $requete->fetch() ?: null;
}

function rapproDernierValide(PDO $pdo, string $compte): ?array
{
    $requete = $pdo->prepare("SELECT * FROM rapprochements_bancaires WHERE compte = :compte AND statut = 'valide'
                              ORDER BY date_releve DESC, id DESC LIMIT 1");
    $requete->execute([':compte' => $compte]);
    return $requete->fetch() ?: null;
}

// null si la date du relevé est acceptable, sinon le message d'erreur.
function rapproControlerDate(PDO $pdo, string $compte, string $date): ?string
{
    if (!tresoDateValide($date)) {
        return 'La date du relevé est invalide.';
    }
    if ($date > date('Y-m-d')) {
        return 'La date du relevé ne peut pas dépasser la date du jour.';
    }
    $dernier = rapproDernierValide($pdo, $compte);
    if ($dernier && $date <= (string) $dernier['date_releve']) {
        return 'La date du relevé doit être postérieure au dernier rapprochement validé (' . tresoDateFr((string) $dernier['date_releve']) . ').';
    }
    return null;
}

// Écritures pointables : mouvements réels du compte (hors clôture et à-nouveau) datés jusqu'au $date,
// qui ne sont pas pointés dans un autre rapprochement.
function rapproEcritures(PDO $pdo, string $compte, string $date, int $rapprochementId): array
{
    $requete = $pdo->prepare("SELECT e.id, e.date, e.piece, e.type_journal, e.libelle_piece,
            COALESCE(e.debit, 0) AS debit, COALESCE(e.credit, 0) AS credit, p.rapprochement_id
        FROM comptes_syscohada8 e
        LEFT JOIN rapprochement_pointages p ON p.ecriture_id = e.id
        WHERE e.compte = :compte AND e.date IS NOT NULL AND e.date <= :date
          AND (COALESCE(e.debit, 0) <> 0 OR COALESCE(e.credit, 0) <> 0)
          AND LOWER(TRIM(COALESCE(e.type_journal, ''))) NOT IN ('clôture', 'cloture', 'à nouveau', 'a nouveau')
          AND (p.ecriture_id IS NULL OR p.rapprochement_id = :rapprochement)
        ORDER BY e.date, e.piece, e.id");
    $requete->execute([':compte' => $compte, ':date' => $date, ':rapprochement' => $rapprochementId]);
    return $requete->fetchAll();
}

// État de rapprochement d'un rapprochement en cours, d'après les pointages enregistrés.
function rapproEtat(PDO $pdo, array $rappro): array
{
    $compte = (string) $rappro['compte'];
    $id = (int) $rappro['id'];
    $soldeComptable = tresoSoldesAu($pdo, (string) $rappro['date_releve'], $compte)[$compte] ?? 0.0;
    $ecritures = rapproEcritures($pdo, $compte, (string) $rappro['date_releve'], $id);
    $debitsNonPointes = 0.0;
    $creditsNonPointes = 0.0;
    $nbPointees = 0;
    foreach ($ecritures as $ecriture) {
        if ((int) $ecriture['rapprochement_id'] === $id) {
            $nbPointees++;
            continue;
        }
        $debitsNonPointes += (float) $ecriture['debit'];
        $creditsNonPointes += (float) $ecriture['credit'];
    }
    $theorique = $soldeComptable - $debitsNonPointes + $creditsNonPointes;
    return [
        'ecritures' => $ecritures,
        'solde_comptable' => $soldeComptable,
        'debits_non_pointes' => $debitsNonPointes,
        'credits_non_pointes' => $creditsNonPointes,
        'theorique' => $theorique,
        'ecart' => (float) $rappro['solde_releve'] - $theorique,
        'nb_pointees' => $nbPointees,
    ];
}

// Trace dans le journal d'audit, s'il existe (sans jamais bloquer l'opération).
function rapproAudit(PDO $pdo, string $evenement, string $detail): void
{
    try {
        if (tresoTableExiste($pdo, 'journal_audit')) {
            $pdo->prepare('INSERT INTO journal_audit (evenement, utilisateur_id, detail, adresse_ip) VALUES (:evenement, :utilisateur, :detail, :ip)')
                ->execute([
                    ':evenement' => $evenement,
                    ':utilisateur' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null,
                    ':detail' => $detail,
                    ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                ]);
        }
    } catch (Throwable $exception) {
        error_log('Rapprochement (audit) : ' . $exception->getMessage());
    }
}

$erreur = '';
$succes = '';
if (!empty($_SESSION['rappro_flash']) && is_array($_SESSION['rappro_flash'])) {
    $succes = (string) ($_SESSION['rappro_flash']['succes'] ?? '');
    $erreur = (string) ($_SESSION['rappro_flash']['erreur'] ?? '');
    unset($_SESSION['rappro_flash']);
}

$compte = preg_replace('/\D+/', '', (string) ($_POST['compte'] ?? $_GET['compte'] ?? ''));
if ($compte !== '' && !rapproCompteValide($compte)) {
    $erreur = $erreur ?: 'Le rapprochement bancaire concerne uniquement les comptes de banque (52, 53 et 56).';
    $compte = '';
}
$voir = (int) ($_GET['voir'] ?? 0);

$comptesBancaires = [];
$resume = [];
$enCours = null;
$etat = null;
$dernierValide = null;
$historique = [];
$detail = null;
$detailLignes = [];
$orphelins = 0;

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $pdo->exec("CREATE TABLE IF NOT EXISTS rapprochements_bancaires (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        compte VARCHAR(20) NOT NULL,
        date_releve DATE NOT NULL,
        solde_releve DECIMAL(18,2) NOT NULL,
        statut VARCHAR(10) NOT NULL DEFAULT 'en_cours',
        solde_comptable DECIMAL(18,2) NULL,
        debits_non_pointes DECIMAL(18,2) NULL,
        credits_non_pointes DECIMAL(18,2) NULL,
        utilisateur_id INT UNSIGNED NULL,
        valide_par INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        valide_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_rappro_compte (compte, statut, date_releve)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Une écriture ne peut être pointée que dans un seul rapprochement (clé primaire sur ecriture_id).
    // Les montants sont mémorisés pour détecter une écriture modifiée ou supprimée après pointage.
    $pdo->exec("CREATE TABLE IF NOT EXISTS rapprochement_pointages (
        ecriture_id INT UNSIGNED NOT NULL,
        rapprochement_id INT UNSIGNED NOT NULL,
        date_ecriture DATE NULL,
        piece INT NULL,
        libelle VARCHAR(255) NOT NULL DEFAULT '',
        debit DECIMAL(18,2) NOT NULL DEFAULT 0,
        credit DECIMAL(18,2) NOT NULL DEFAULT 0,
        pointe_le TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (ecriture_id),
        KEY idx_pointage_rappro (rapprochement_id),
        CONSTRAINT fk_pointage_rappro FOREIGN KEY (rapprochement_id) REFERENCES rapprochements_bancaires (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        if (!rapproCompteValide($compte)) {
            rapproRediriger('', '', 'Choisissez un compte de banque (52, 53 ou 56).');
        }

        if ($action === 'creer') {
            $date = trim((string) ($_POST['date_releve'] ?? ''));
            $solde = rapproMontantSaisi((string) ($_POST['solde_releve'] ?? ''));
            $message = rapproControlerDate($pdo, $compte, $date);
            if ($message !== null) {
                rapproRediriger($compte, '', $message);
            }
            if ($solde === null) {
                rapproRediriger($compte, '', 'Saisissez le solde du relevé en ' . monnaieDevise() . ' (négatif en cas de découvert).');
            }
            if (rapproEnCours($pdo, $compte)) {
                rapproRediriger($compte, '', 'Un rapprochement est déjà en cours pour ce compte : terminez-le ou supprimez-le.');
            }
            $pdo->prepare('INSERT INTO rapprochements_bancaires (compte, date_releve, solde_releve, utilisateur_id) VALUES (:compte, :date, :solde, :utilisateur)')
                ->execute([':compte' => $compte, ':date' => $date, ':solde' => $solde, ':utilisateur' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null]);
            rapproRediriger($compte, 'Rapprochement au ' . tresoDateFr($date) . ' créé : cochez les écritures qui figurent sur le relevé.', '');
        }

        $id = (int) ($_POST['rapprochement_id'] ?? 0);
        $rappro = $id > 0 ? rapproCharger($pdo, $id) : null;
        if (!$rappro || (string) $rappro['compte'] !== $compte) {
            rapproRediriger($compte, '', 'Rapprochement introuvable.');
        }

        if ($action === 'devalider') {
            $dernier = rapproDernierValide($pdo, $compte);
            if ($rappro['statut'] !== 'valide' || !$dernier || (int) $dernier['id'] !== $id) {
                rapproRediriger($compte, '', 'Seul le dernier rapprochement validé du compte peut être rouvert.');
            }
            if (rapproEnCours($pdo, $compte)) {
                rapproRediriger($compte, '', 'Supprimez d’abord le rapprochement en cours avant de rouvrir le précédent.');
            }
            $pdo->prepare("UPDATE rapprochements_bancaires SET statut = 'en_cours', valide_at = NULL, valide_par = NULL,
                           solde_comptable = NULL, debits_non_pointes = NULL, credits_non_pointes = NULL WHERE id = :id")
                ->execute([':id' => $id]);
            rapproAudit($pdo, 'RAPPROCHEMENT_ROUVERT', 'Compte ' . $compte . ', relevé du ' . tresoDateFr((string) $rappro['date_releve']));
            rapproRediriger($compte, 'Le rapprochement au ' . tresoDateFr((string) $rappro['date_releve']) . ' est rouvert : vous pouvez corriger le pointage.', '');
        }

        if ($rappro['statut'] !== 'en_cours') {
            rapproRediriger($compte, '', 'Ce rapprochement est validé : il ne peut plus être modifié.');
        }

        if ($action === 'supprimer') {
            // Suppression explicite des pointages (sans dépendre de la clé étrangère, absente d'une table copiée).
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM rapprochement_pointages WHERE rapprochement_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM rapprochements_bancaires WHERE id = :id')->execute([':id' => $id]);
            $pdo->commit();
            rapproRediriger($compte, 'Rapprochement en cours supprimé (les écritures pointées sont libérées).', '');
        }

        if ($action === 'modifier') {
            $date = trim((string) ($_POST['date_releve'] ?? ''));
            $solde = rapproMontantSaisi((string) ($_POST['solde_releve'] ?? ''));
            $message = rapproControlerDate($pdo, $compte, $date);
            if ($message !== null) {
                rapproRediriger($compte, '', $message);
            }
            if ($solde === null) {
                rapproRediriger($compte, '', 'Saisissez le solde du relevé en ' . monnaieDevise() . ' (négatif en cas de découvert).');
            }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE rapprochements_bancaires SET date_releve = :date, solde_releve = :solde WHERE id = :id')
                ->execute([':date' => $date, ':solde' => $solde, ':id' => $id]);
            // Les écritures pointées postérieures à la nouvelle date ne peuvent plus figurer sur ce relevé.
            $pdo->prepare('DELETE p FROM rapprochement_pointages p
                           LEFT JOIN comptes_syscohada8 e ON e.id = p.ecriture_id
                           WHERE p.rapprochement_id = :id AND (e.id IS NULL OR e.date > :date)')
                ->execute([':id' => $id, ':date' => $date]);
            $pdo->commit();
            rapproRediriger($compte, 'Relevé modifié : date ' . tresoDateFr($date) . ', solde ' . tresoMontant($solde) . '.', '');
        }

        if ($action === 'pointer') {
            $selection = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['pointees'] ?? [])),
                static fn ($valeur) => $valeur > 0
            )));
            $pdo->beginTransaction();
            $verrou = $pdo->prepare('SELECT statut FROM rapprochements_bancaires WHERE id = :id FOR UPDATE');
            $verrou->execute([':id' => $id]);
            if ($verrou->fetchColumn() !== 'en_cours') {
                $pdo->rollBack();
                rapproRediriger($compte, '', 'Ce rapprochement a été validé ou supprimé entre-temps.');
            }
            $eligibles = [];
            foreach (rapproEcritures($pdo, $compte, (string) $rappro['date_releve'], $id) as $ecriture) {
                $eligibles[(int) $ecriture['id']] = $ecriture;
            }
            $pdo->prepare('DELETE FROM rapprochement_pointages WHERE rapprochement_id = :id')->execute([':id' => $id]);
            $inserer = $pdo->prepare('INSERT INTO rapprochement_pointages (ecriture_id, rapprochement_id, date_ecriture, piece, libelle, debit, credit)
                                      VALUES (:ecriture, :rapprochement, :date, :piece, :libelle, :debit, :credit)');
            $nombre = 0;
            foreach ($selection as $ecritureId) {
                if (!isset($eligibles[$ecritureId])) {
                    continue;
                }
                $ecriture = $eligibles[$ecritureId];
                $inserer->execute([
                    ':ecriture' => $ecritureId,
                    ':rapprochement' => $id,
                    ':date' => $ecriture['date'],
                    ':piece' => $ecriture['piece'] !== null ? (int) $ecriture['piece'] : null,
                    ':libelle' => mb_substr(trim((string) $ecriture['libelle_piece']), 0, 255),
                    ':debit' => (float) $ecriture['debit'],
                    ':credit' => (float) $ecriture['credit'],
                ]);
                $nombre++;
            }

            if (!empty($_POST['valider'])) {
                $etatValidation = rapproEtat($pdo, $rappro);
                if (!montantsEgaux($etatValidation['ecart'], 0)) {
                    $pdo->commit();
                    rapproRediriger($compte, '', 'Pointage enregistré (' . $nombre . ' écriture(s)), mais le rapprochement ne peut pas être validé : il reste un écart de '
                        . tresoMontant($etatValidation['ecart']) . ' avec le relevé.');
                }
                $pdo->prepare("UPDATE rapprochements_bancaires SET statut = 'valide', valide_at = NOW(), valide_par = :utilisateur,
                               solde_comptable = :solde, debits_non_pointes = :debits, credits_non_pointes = :credits WHERE id = :id")
                    ->execute([
                        ':utilisateur' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null,
                        ':solde' => montantArrondi($etatValidation['solde_comptable']),
                        ':debits' => montantArrondi($etatValidation['debits_non_pointes']),
                        ':credits' => montantArrondi($etatValidation['credits_non_pointes']),
                        ':id' => $id,
                    ]);
                $pdo->commit();
                rapproAudit($pdo, 'RAPPROCHEMENT_VALIDE', 'Compte ' . $compte . ', relevé du ' . tresoDateFr((string) $rappro['date_releve'])
                    . ', solde ' . tresoMontant($rappro['solde_releve']) . ', ' . $nombre . ' écriture(s) pointée(s)');
                rapproRediriger($compte, 'Rapprochement au ' . tresoDateFr((string) $rappro['date_releve']) . ' validé : ' . $nombre . ' écriture(s) pointée(s), aucun écart.', '');
            }

            $pdo->commit();
            rapproRediriger($compte, 'Pointage enregistré : ' . $nombre . ' écriture(s) pointée(s).', '');
        }

        rapproRediriger($compte, '', 'Action inconnue.');
    }

    // Comptes de banque : comptes imputables du plan et comptes ayant des écritures.
    foreach ($pdo->query("SELECT TRIM(code) AS code, MAX(TRIM(libelle)) AS libelle FROM comptes_syscohada8
                          WHERE compte_mouvement = 1 AND LEFT(TRIM(code), 2) IN ('52', '53', '56')
                          GROUP BY TRIM(code)")->fetchAll() as $ligne) {
        $comptesBancaires[(string) $ligne['code']] = (string) $ligne['libelle'];
    }
    foreach ($pdo->query("SELECT TRIM(CAST(compte AS CHAR)) AS code, MAX(TRIM(intitule_compte)) AS libelle FROM comptes_syscohada8
                          WHERE compte <> 0 AND date IS NOT NULL AND LEFT(TRIM(CAST(compte AS CHAR)), 2) IN ('52', '53', '56')
                          GROUP BY TRIM(CAST(compte AS CHAR))")->fetchAll() as $ligne) {
        $code = (string) $ligne['code'];
        if (($comptesBancaires[$code] ?? '') === '') {
            $comptesBancaires[$code] = (string) $ligne['libelle'];
        }
    }
    if ($compte !== '' && !isset($comptesBancaires[$compte])) {
        $comptesBancaires[$compte] = '';
    }
    ksort($comptesBancaires, SORT_STRING);

    // Synthèse : comptes de banque qui ont un solde ou un rapprochement.
    $soldesDuJour = tresoSoldesAu($pdo, date('Y-m-d'));
    $suivi = [];
    foreach ($pdo->query("SELECT compte,
                                 MAX(CASE WHEN statut = 'valide' THEN date_releve END) AS dernier_valide,
                                 MAX(CASE WHEN statut = 'en_cours' THEN date_releve END) AS en_cours
                          FROM rapprochements_bancaires GROUP BY compte")->fetchAll() as $ligne) {
        $suivi[(string) $ligne['compte']] = $ligne;
    }
    foreach ($comptesBancaires as $code => $libelle) {
        $code = (string) $code;
        if (!array_key_exists($code, $soldesDuJour) && !isset($suivi[$code])) {
            continue;
        }
        $resume[$code] = [
            'libelle' => $libelle,
            'solde' => $soldesDuJour[$code] ?? 0.0,
            'dernier_valide' => $suivi[$code]['dernier_valide'] ?? null,
            'en_cours' => $suivi[$code]['en_cours'] ?? null,
        ];
    }

    if ($compte !== '') {
        $enCours = rapproEnCours($pdo, $compte);
        $dernierValide = rapproDernierValide($pdo, $compte);
        if ($enCours) {
            $etat = rapproEtat($pdo, $enCours);
        }

        $requete = $pdo->prepare("SELECT r.*, (SELECT COUNT(*) FROM rapprochement_pointages p WHERE p.rapprochement_id = r.id) AS nb_pointees
                                  FROM rapprochements_bancaires r
                                  WHERE r.compte = :compte AND r.statut = 'valide'
                                  ORDER BY r.date_releve DESC, r.id DESC");
        $requete->execute([':compte' => $compte]);
        $historique = $requete->fetchAll();

        if ($voir > 0) {
            $detail = rapproCharger($pdo, $voir);
            if (!$detail || (string) $detail['compte'] !== $compte || $detail['statut'] !== 'valide') {
                $detail = null;
            } else {
                $requete = $pdo->prepare('SELECT * FROM rapprochement_pointages WHERE rapprochement_id = :id ORDER BY date_ecriture, piece, ecriture_id');
                $requete->execute([':id' => $voir]);
                $detailLignes = $requete->fetchAll();
            }
        }

        // Écritures pointées qui ont été supprimées, déplacées ou modifiées après le pointage.
        $requete = $pdo->prepare("SELECT COUNT(*) FROM rapprochement_pointages p
                                  JOIN rapprochements_bancaires r ON r.id = p.rapprochement_id
                                  LEFT JOIN comptes_syscohada8 e ON e.id = p.ecriture_id
                                  WHERE r.compte = :compte AND r.statut = 'valide'
                                    AND (e.id IS NULL OR e.compte <> CAST(r.compte AS UNSIGNED)
                                         OR COALESCE(e.debit, 0) <> p.debit OR COALESCE(e.credit, 0) <> p.credit
                                         OR e.date <> p.date_ecriture)");
        $requete->execute([':compte' => $compte]);
        $orphelins = (int) $requete->fetchColumn();
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Rapprochement bancaire : ' . $exception->getMessage());
    $erreur = 'Opération impossible : la base de données n’a pas pu être lue ou mise à jour. Réessayez.';
    $enCours = null;
    $etat = null;
}

$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');
$libelleCompte = $compte !== '' ? trim($compte . ' ' . ($comptesBancaires[$compte] ?? '')) : '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapprochement bancaire</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #eef0f3; color: #2b2f36; }
        .rappro-zone { display: flex; min-height: calc(100vh - 38px); }
        .rappro-sidebar { width: 60px; min-width: 60px; }
        .rappro-contenu { flex: 1; min-width: 0; padding: 20px; }
        .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); padding: 18px; margin-bottom: 18px; }
        .carte h1 { margin: 0 0 6px; font-size: 20px; }
        .carte h2 { margin: 0 0 12px; font-size: 15px; }
        .carte p.aide { margin: 0 0 14px; color: #5b6370; font-size: 13px; }
        .message { margin: 0 0 14px; padding: 10px 12px; border-radius: 6px; border: 1px solid; font-size: 13px; }
        .message.succes { background: #e9f7ee; border-color: #a7d6b0; color: #1e5d32; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .message.info { background: #fff7ec; border-color: #f2d2a8; color: #7a4a10; }
        .formulaire { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .formulaire label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        .formulaire input, .formulaire select { min-height: 36px; box-sizing: border-box; border: 1px solid #cfd5dd; border-radius: 6px; padding: 6px 10px; font-size: 14px; }
        .formulaire select { min-width: 280px; }
        .encadre { background: #f8f9fb; border: 1px solid #e3e6eb; border-radius: 6px; padding: 14px; }
        .btn { min-height: 36px; border: 1px solid transparent; border-radius: 6px; padding: 0 16px; font-weight: 700; font-size: 14px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }
        .btn.principal { background: #f28c1b; color: #fff; }
        .btn.valider { background: #1f7a3d; color: #fff; }
        .btn.contour { background: #fff; color: #c25a00; border-color: #f2b77a; }
        .btn.danger { background: #fff; color: #b3261e; border-color: #f2c4c0; }
        .btn:hover { filter: brightness(1.06); }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 14px; }
        .actions form { margin: 0; }
        .tableau { overflow-x: auto; }
        table.rappro { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.rappro th, table.rappro td { padding: 6px 8px; border-bottom: 1px solid #eceff3; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.rappro th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .3px; }
        table.rappro td.gauche, table.rappro th.gauche { text-align: left; white-space: normal; }
        table.rappro td.centre, table.rappro th.centre { text-align: center; }
        table.rappro tr.pointee td { background: #eef7f0; }
        table.rappro tr.total td { background: #eef3f8; font-weight: 700; border-top: 2px solid #c6d2de; }
        table.rappro input[type=checkbox] { width: 17px; height: 17px; cursor: pointer; }
        .etat { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin-bottom: 14px; }
        .etat div { background: #f8f9fb; border: 1px solid #e3e6eb; border-radius: 6px; padding: 10px 12px; }
        .etat span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .4px; color: #6b7380; margin-bottom: 4px; }
        .etat strong { display: block; min-height: 1.25em; font-size: 16px; font-variant-numeric: tabular-nums; }
        .etat .ecart-ok { background: #e9f7ee; border-color: #a7d6b0; }
        .etat .ecart-ok strong { color: #1f7a3d; }
        .etat .ecart-ko { background: #fdeceb; border-color: #f2c4c0; }
        .etat .ecart-ko strong { color: #b3261e; }
        .compte { font-weight: 700; color: #2c5d8f; }
        .negatif { color: #b3261e; font-weight: 700; }
        .statut { display: inline-block; border-radius: 10px; padding: 2px 8px; font-size: 11px; font-weight: 700; }
        .statut.cours { background: #fff1e0; color: #8a4300; }
        .statut.ok { background: #e9f7ee; color: #1e5d32; }
        .legende { font-size: 12px; color: #5b6370; margin-top: 10px; }
        @media (max-width: 900px) {
            .rappro-zone { display: block; }
            .rappro-sidebar { display: none; }
            .rappro-contenu { padding: 10px; }
            .formulaire select { min-width: 0; width: 100%; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Rapprochement bancaire</div>

    <div class="java3 rappro-zone">
        <aside class="java4 rappro-sidebar" aria-hidden="true">
            <a href="tableau.php"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="rappro-contenu">
            <section class="carte">
                <h1>Rapprochement bancaire</h1>
                <p class="aide">Comparez un compte de banque de la comptabilité avec le relevé de la banque : cochez les écritures qui figurent sur le relevé. Les écritures non cochées (chèques émis non encore débités, remises non encore créditées…) expliquent la différence entre les deux soldes. Le rapprochement est validé quand il n’y a plus d’écart. Voir aussi la <a href="gestion_tresorerie.php">gestion de la trésorerie</a>.</p>

                <?php if ($erreur !== ''): ?><div class="message erreur" role="alert"><?php echo tresoEchapper($erreur); ?></div><?php endif; ?>
                <?php if ($succes !== ''): ?><div class="message succes" role="status"><?php echo tresoEchapper($succes); ?></div><?php endif; ?>

                <form method="get" class="formulaire" action="rapprochement_bancaire.php">
                    <label>Compte de banque
                        <select name="compte" required>
                            <option value="">— Choisir un compte (52, 53, 56) —</option>
                            <?php foreach ($comptesBancaires as $code => $libelle): ?>
                                <option value="<?php echo tresoEchapper($code); ?>"<?php echo (string) $code === $compte ? ' selected' : ''; ?>><?php echo tresoEchapper(trim($code . ' - ' . $libelle, ' -')); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="btn contour">Ouvrir</button>
                </form>
                <?php if ($comptesBancaires === [] && $erreur === ''): ?>
                    <p class="legende">Aucun compte de banque (52, 53, 56) dans le plan comptable ni dans les écritures.</p>
                <?php endif; ?>
            </section>

            <?php if ($compte === '' && $resume !== []): ?>
                <section class="carte">
                    <h2>Suivi des comptes de banque</h2>
                    <div class="tableau">
                        <table class="rappro">
                            <thead><tr><th class="gauche">Compte</th><th>Solde comptable au <?php echo tresoEchapper(tresoDateFr(date('Y-m-d'))); ?></th><th class="gauche">Dernier rapprochement validé</th><th class="gauche">En cours</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($resume as $code => $ligne): ?>
                                    <tr>
                                        <td class="gauche"><span class="compte"><?php echo tresoEchapper($code); ?></span> <?php echo tresoEchapper($ligne['libelle']); ?></td>
                                        <td class="<?php echo $ligne['solde'] < 0 ? 'negatif' : ''; ?>"><?php echo tresoMontant($ligne['solde']); ?></td>
                                        <td class="gauche"><?php echo $ligne['dernier_valide'] ? tresoEchapper(tresoDateFr((string) $ligne['dernier_valide'])) : '<span style="color:#8a919c">Jamais</span>'; ?></td>
                                        <td class="gauche"><?php echo $ligne['en_cours'] ? '<span class="statut cours">Relevé du ' . tresoEchapper(tresoDateFr((string) $ligne['en_cours'])) . '</span>' : ''; ?></td>
                                        <td><a class="btn contour" href="rapprochement_bancaire.php?<?php echo tresoEchapper(http_build_query(['compte' => $code])); ?>">Ouvrir</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($compte !== ''): ?>
                <?php if ($orphelins > 0): ?>
                    <div class="message info" role="status">Attention : <?php echo (int) $orphelins; ?> écriture(s) pointée(s) dans un rapprochement validé ont été supprimées ou modifiées depuis. Le prochain rapprochement de ce compte risque de présenter un écart : vérifiez ces pièces, ou rouvrez le dernier rapprochement.</div>
                <?php endif; ?>

                <?php if (!$enCours): ?>
                    <section class="carte">
                        <h2>Nouveau rapprochement — <?php echo tresoEchapper($libelleCompte); ?></h2>
                        <?php if ($dernierValide): ?>
                            <p class="aide">Dernier rapprochement validé : relevé du <?php echo tresoEchapper(tresoDateFr((string) $dernierValide['date_releve'])); ?>, solde <?php echo tresoMontant($dernierValide['solde_releve']); ?>. Le nouveau relevé doit être daté après.</p>
                        <?php else: ?>
                            <p class="aide">Premier rapprochement de ce compte : toutes les écritures passées jusqu’à la date du relevé seront proposées au pointage.</p>
                        <?php endif; ?>
                        <form method="post" class="formulaire encadre" action="rapprochement_bancaire.php">
                            <input type="hidden" name="csrf_token" value="<?php echo tresoEchapper($jetonCsrf); ?>">
                            <input type="hidden" name="action" value="creer">
                            <input type="hidden" name="compte" value="<?php echo tresoEchapper($compte); ?>">
                            <label>Date du relevé
                                <input type="date" name="date_releve" max="<?php echo tresoEchapper(date('Y-m-d')); ?>" value="<?php echo tresoEchapper(date('Y-m-d')); ?>" required>
                            </label>
                            <label>Solde du relevé (<?php echo htmlspecialchars(monnaieDevise()); ?>, négatif si découvert)
                                <input type="text" name="solde_releve" inputmode="decimal" pattern="-?[0-9 ]+([,.][0-9]+)?" placeholder="Ex. 1 250 000" required autocomplete="off">
                            </label>
                            <button type="submit" class="btn principal">Commencer le rapprochement</button>
                        </form>
                    </section>
                <?php else: ?>
                    <section class="carte">
                        <h2>Rapprochement en cours — <?php echo tresoEchapper($libelleCompte); ?>, relevé du <?php echo tresoEchapper(tresoDateFr((string) $enCours['date_releve'])); ?></h2>

                        <form method="post" class="formulaire encadre" action="rapprochement_bancaire.php">
                            <input type="hidden" name="csrf_token" value="<?php echo tresoEchapper($jetonCsrf); ?>">
                            <input type="hidden" name="action" value="modifier">
                            <input type="hidden" name="compte" value="<?php echo tresoEchapper($compte); ?>">
                            <input type="hidden" name="rapprochement_id" value="<?php echo (int) $enCours['id']; ?>">
                            <label>Date du relevé
                                <input type="date" name="date_releve" max="<?php echo tresoEchapper(date('Y-m-d')); ?>" value="<?php echo tresoEchapper((string) $enCours['date_releve']); ?>" required>
                            </label>
                            <label>Solde du relevé (<?php echo htmlspecialchars(monnaieDevise()); ?>)
                                <input type="text" name="solde_releve" inputmode="decimal" pattern="-?[0-9 ]+([,.][0-9]+)?" value="<?php echo (float) $enCours['solde_releve']; ?>" required autocomplete="off">
                            </label>
                            <button type="submit" class="btn contour">Modifier le relevé</button>
                        </form>

                        <?php if ($etat !== null): ?>
                            <?php
                            $ecartNul = montantsEgaux($etat['ecart'], 0);
                            // L'écart reste vide tant qu'aucune écriture n'est cochée.
                            $ecartVide = (int) $etat['nb_pointees'] === 0;
                            ?>
                            <h2 style="margin-top:18px">État de rapprochement</h2>
                            <div class="etat" id="etat-direct"
                                 data-solde-comptable="<?php echo tresoEchapper((string) $etat['solde_comptable']); ?>"
                                 data-releve="<?php echo tresoEchapper((string) $enCours['solde_releve']); ?>">
                                <div><span>Solde comptable au <?php echo tresoEchapper(tresoDateFr((string) $enCours['date_releve'])); ?></span><strong><?php echo tresoMontant($etat['solde_comptable']); ?></strong></div>
                                <div><span>− Débits non pointés</span><strong id="np-debits"><?php echo tresoMontant($etat['debits_non_pointes']); ?></strong></div>
                                <div><span>+ Crédits non pointés</span><strong id="np-credits"><?php echo tresoMontant($etat['credits_non_pointes']); ?></strong></div>
                                <div><span>= Solde bancaire théorique</span><strong id="theorique"><?php echo tresoMontant($etat['theorique']); ?></strong></div>
                                <div><span>Solde du relevé</span><strong><?php echo tresoMontant($enCours['solde_releve']); ?></strong></div>
                                <div id="bloc-ecart" class="<?php echo $ecartVide ? '' : ($ecartNul ? 'ecart-ok' : 'ecart-ko'); ?>"><span>Écart (relevé − théorique)</span><strong id="ecart"><?php echo $ecartVide ? '' : tresoMontant($etat['ecart']); ?></strong></div>
                            </div>
                            <p class="legende" id="explication-ecart"<?php echo ($ecartNul || $ecartVide) ? ' hidden' : ''; ?>>Un écart restant correspond souvent à des opérations du relevé absentes de la comptabilité (frais bancaires, agios, virements reçus…) : enregistrez-les dans la <a href="saisie_journal.php">saisie du journal</a>, puis pointez-les ici. Il peut aussi venir d’une erreur de montant ou de pointage.</p>

                            <form method="post" action="rapprochement_bancaire.php" id="form-pointage">
                                <input type="hidden" name="csrf_token" value="<?php echo tresoEchapper($jetonCsrf); ?>">
                                <input type="hidden" name="action" value="pointer">
                                <input type="hidden" name="compte" value="<?php echo tresoEchapper($compte); ?>">
                                <input type="hidden" name="rapprochement_id" value="<?php echo (int) $enCours['id']; ?>">

                                <?php if ($etat['ecritures'] === []): ?>
                                    <div class="message info">Aucune écriture à pointer sur ce compte jusqu’au <?php echo tresoEchapper(tresoDateFr((string) $enCours['date_releve'])); ?>.</div>
                                <?php else: ?>
                                    <div class="tableau">
                                        <table class="rappro">
                                            <thead>
                                                <tr>
                                                    <th class="centre"><input type="checkbox" id="tout-pointer" title="Tout cocher / tout décocher" aria-label="Tout cocher"></th>
                                                    <th class="gauche">Date</th>
                                                    <th>Pièce</th>
                                                    <th class="gauche">Journal</th>
                                                    <th class="gauche">Libellé</th>
                                                    <th>Débit (entrée)</th>
                                                    <th>Crédit (sortie)</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($etat['ecritures'] as $ecriture): ?>
                                                    <?php $pointee = (int) $ecriture['rapprochement_id'] === (int) $enCours['id']; ?>
                                                    <tr class="<?php echo $pointee ? 'pointee' : ''; ?>">
                                                        <td class="centre"><input type="checkbox" class="case-pointage" name="pointees[]" value="<?php echo (int) $ecriture['id']; ?>"
                                                            data-debit="<?php echo (float) $ecriture['debit']; ?>" data-credit="<?php echo (float) $ecriture['credit']; ?>"
                                                            aria-label="Pointer la pièce <?php echo (int) $ecriture['piece']; ?>"<?php echo $pointee ? ' checked' : ''; ?>></td>
                                                        <td class="gauche"><?php echo tresoEchapper(tresoDateFr((string) $ecriture['date'])); ?></td>
                                                        <td><?php echo (int) $ecriture['piece']; ?></td>
                                                        <td class="gauche"><?php echo tresoEchapper((string) $ecriture['type_journal']); ?></td>
                                                        <td class="gauche"><?php echo tresoEchapper((string) $ecriture['libelle_piece']); ?></td>
                                                        <td><?php echo abs((float) $ecriture['debit']) > 0.0000001 ? tresoMontant($ecriture['debit']) : ''; ?></td>
                                                        <td><?php echo abs((float) $ecriture['credit']) > 0.0000001 ? tresoMontant($ecriture['credit']) : ''; ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    <p class="legende"><span id="nb-pointees"><?php echo (int) $etat['nb_pointees']; ?></span> écriture(s) cochée(s) sur <?php echo count($etat['ecritures']); ?>. Les montants de l’état se mettent à jour quand vous cochez ; pensez à enregistrer.</p>
                                <?php endif; ?>

                                <div class="actions">
                                    <button type="submit" class="btn principal">Enregistrer le pointage</button>
                                    <button type="submit" class="btn valider" name="valider" value="1" onclick="return confirm('Valider ce rapprochement ? Il ne pourra plus être modifié (sauf en le rouvrant).');">Enregistrer et valider</button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <div class="actions">
                            <form method="post" action="rapprochement_bancaire.php" onsubmit="return confirm('Supprimer ce rapprochement en cours ? Les écritures pointées seront libérées.');">
                                <input type="hidden" name="csrf_token" value="<?php echo tresoEchapper($jetonCsrf); ?>">
                                <input type="hidden" name="action" value="supprimer">
                                <input type="hidden" name="compte" value="<?php echo tresoEchapper($compte); ?>">
                                <input type="hidden" name="rapprochement_id" value="<?php echo (int) $enCours['id']; ?>">
                                <button type="submit" class="btn danger">Supprimer ce rapprochement</button>
                            </form>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="carte">
                    <h2>Rapprochements validés — <?php echo tresoEchapper($libelleCompte); ?></h2>
                    <?php if ($historique === []): ?>
                        <div class="message info">Aucun rapprochement validé pour ce compte.</div>
                    <?php else: ?>
                        <div class="tableau">
                            <table class="rappro">
                                <thead><tr><th class="gauche">Relevé du</th><th>Solde du relevé</th><th>Solde comptable</th><th>Débits non pointés</th><th>Crédits non pointés</th><th>Écritures pointées</th><th class="gauche">Validé le</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($historique as $index => $ligne): ?>
                                        <tr>
                                            <td class="gauche"><span class="statut ok">Validé</span> <?php echo tresoEchapper(tresoDateFr((string) $ligne['date_releve'])); ?></td>
                                            <td><?php echo tresoMontant($ligne['solde_releve']); ?></td>
                                            <td><?php echo tresoMontant($ligne['solde_comptable']); ?></td>
                                            <td><?php echo tresoMontant($ligne['debits_non_pointes']); ?></td>
                                            <td><?php echo tresoMontant($ligne['credits_non_pointes']); ?></td>
                                            <td><?php echo (int) $ligne['nb_pointees']; ?></td>
                                            <td class="gauche"><?php echo tresoEchapper(tresoDateFr((string) $ligne['valide_at']) . ' ' . substr((string) $ligne['valide_at'], 11, 5)); ?></td>
                                            <td>
                                                <div class="actions" style="margin:0;justify-content:flex-end">
                                                    <a class="btn contour" href="rapprochement_bancaire.php?<?php echo tresoEchapper(http_build_query(['compte' => $compte, 'voir' => (int) $ligne['id']])); ?>">Détail</a>
                                                    <?php if ($index === 0 && !$enCours): ?>
                                                        <form method="post" action="rapprochement_bancaire.php" onsubmit="return confirm('Rouvrir ce rapprochement pour corriger le pointage ?');">
                                                            <input type="hidden" name="csrf_token" value="<?php echo tresoEchapper($jetonCsrf); ?>">
                                                            <input type="hidden" name="action" value="devalider">
                                                            <input type="hidden" name="compte" value="<?php echo tresoEchapper($compte); ?>">
                                                            <input type="hidden" name="rapprochement_id" value="<?php echo (int) $ligne['id']; ?>">
                                                            <button type="submit" class="btn danger">Rouvrir</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="legende">Solde comptable − débits non pointés + crédits non pointés = solde du relevé. Seul le dernier rapprochement validé peut être rouvert.</p>
                    <?php endif; ?>
                </section>

                <?php if ($detail !== null): ?>
                    <section class="carte">
                        <h2>Écritures pointées sur le relevé du <?php echo tresoEchapper(tresoDateFr((string) $detail['date_releve'])); ?></h2>
                        <?php if ($detailLignes === []): ?>
                            <div class="message info">Aucune écriture pointée dans ce rapprochement.</div>
                        <?php else: ?>
                            <div class="tableau">
                                <table class="rappro">
                                    <thead><tr><th class="gauche">Date</th><th>Pièce</th><th class="gauche">Libellé</th><th>Débit</th><th>Crédit</th></tr></thead>
                                    <tbody>
                                        <?php $totalDebit = 0; $totalCredit = 0; ?>
                                        <?php foreach ($detailLignes as $ligne): $totalDebit += (float) $ligne['debit']; $totalCredit += (float) $ligne['credit']; ?>
                                            <tr>
                                                <td class="gauche"><?php echo tresoEchapper(tresoDateFr((string) $ligne['date_ecriture'])); ?></td>
                                                <td><?php echo $ligne['piece'] !== null ? (int) $ligne['piece'] : ''; ?></td>
                                                <td class="gauche"><?php echo tresoEchapper((string) $ligne['libelle']); ?></td>
                                                <td><?php echo abs((float) $ligne['debit']) > 0.0000001 ? tresoMontant($ligne['debit']) : ''; ?></td>
                                                <td><?php echo abs((float) $ligne['credit']) > 0.0000001 ? tresoMontant($ligne['credit']) : ''; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr class="total"><td class="gauche" colspan="3">Total pointé</td><td><?php echo tresoMontant($totalDebit); ?></td><td><?php echo tresoMontant($totalCredit); ?></td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="legende">Montants mémorisés au moment du pointage.</p>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>
</div>
<script>
var DECIMALES = <?php echo (int) monnaieDecimales(); ?>;
(function () {
    var etat = document.getElementById('etat-direct');
    if (!etat) { return; }
    var soldeComptable = parseFloat(etat.getAttribute('data-solde-comptable')) || 0;
    var releve = parseFloat(etat.getAttribute('data-releve')) || 0;
    var cases = Array.prototype.slice.call(document.querySelectorAll('input.case-pointage'));
    var tout = document.getElementById('tout-pointer');
    function format(valeur) {
        return Number(valeur).toLocaleString('fr-FR', { minimumFractionDigits: DECIMALES, maximumFractionDigits: DECIMALES });
    }
    function ecrire(id, valeur) {
        var element = document.getElementById(id);
        if (element) { element.textContent = valeur; }
    }
    function mettreAJour() {
        var debits = 0, credits = 0, cochees = 0;
        cases.forEach(function (caseACocher) {
            var ligne = caseACocher.closest('tr');
            if (caseACocher.checked) {
                cochees++;
                if (ligne) { ligne.classList.add('pointee'); }
                return;
            }
            if (ligne) { ligne.classList.remove('pointee'); }
            debits += parseFloat(caseACocher.getAttribute('data-debit')) || 0;
            credits += parseFloat(caseACocher.getAttribute('data-credit')) || 0;
        });
        var theorique = soldeComptable - debits + credits;
        var ecart = releve - theorique;
        ecrire('np-debits', format(debits));
        ecrire('np-credits', format(credits));
        ecrire('theorique', format(theorique));
        // L'écart reste vide (et neutre) tant qu'aucune écriture n'est cochée.
        var vide = cochees === 0;
        var nul = Math.abs(ecart) < 0.5 / Math.pow(10, DECIMALES);
        ecrire('ecart', vide ? '' : format(ecart));
        ecrire('nb-pointees', String(cochees));
        var bloc = document.getElementById('bloc-ecart');
        if (bloc) { bloc.className = vide ? '' : (nul ? 'ecart-ok' : 'ecart-ko'); }
        var explication = document.getElementById('explication-ecart');
        if (explication) { explication.hidden = vide || nul; }
        if (tout) { tout.checked = cases.length > 0 && cochees === cases.length; }
    }
    cases.forEach(function (caseACocher) { caseACocher.addEventListener('change', mettreAJour); });
    if (tout) {
        tout.addEventListener('change', function () {
            cases.forEach(function (caseACocher) { caseACocher.checked = tout.checked; });
            mettreAJour();
        });
    }
    mettreAJour();
})();
</script>
</body>
</html>
