<?php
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

// Exercices proposés : ceux définis (« Créer un exercice »), puis les années civiles avec écritures qui ne les
// chevauchent pas. Du plus récent au plus ancien : [exercice => ['debut' => …, 'fin' => …]].
function smtExercices(PDO $pdo): array
{
    $exercices = [];
    $tableExiste = static fn(string $table) => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($table))->fetchColumn() > 0;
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
    return $exercices;
}

// Calcul des états SMT d'une période : livre de trésorerie, compte de résultat et bilan.
function smtCalculer(PDO $pdo, array $periode): array
{
    $tableExiste = static fn(string $table) => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($table))->fetchColumn() > 0;
    $journal = [];
    $recettes = array_fill_keys(array_keys(SMT_RECETTES), 0.0);
    $depenses = array_fill_keys(array_keys(SMT_DEPENSES), 0.0);
    $horsActivite = array_fill_keys(array_keys(SMT_HORS_ACTIVITE), 0.0);
    $comptesTresorerie = [];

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
    return ['journal' => $journal, 'recettes' => $recettes, 'depenses' => $depenses, 'horsActivite' => $horsActivite,
        'comptesTresorerie' => $comptesTresorerie, 'bilan' => $bilan, 'cr' => $cr, 'chiffreAffaires' => $chiffreAffaires,
        'soldesDebut' => $soldesDebut, 'soldesFin' => $soldesFin];
}
