<?php
// Monnaie de tenue des comptes, nombre de décimales et longueur des comptes.
// Ces réglages sont choisis à la création de chaque exercice (table exercices_periodes) ;
// l'application utilise ceux de l'exercice qui contient la date du jour (à défaut, le dernier exercice).

if (!function_exists('monnaieListe')) {
    // Code ISO => [libellé, nombre de décimales]
    function monnaieListe(): array
    {
        return [
            // Monnaies des 17 États membres de l'OHADA (SYSCOHADA révisé).
            'XOF' => ['Franc CFA BCEAO (UEMOA)', 0],   // Bénin, Burkina Faso, Côte d'Ivoire, Guinée-Bissau, Mali, Niger, Sénégal, Togo
            'XAF' => ['Franc CFA BEAC (CEMAC)', 0],    // Cameroun, Centrafrique, Congo, Gabon, Guinée équatoriale, Tchad
            'GNF' => ['Franc guinéen', 0],             // Guinée
            'KMF' => ['Franc comorien', 0],            // Comores
            'CDF' => ['Franc congolais', 2],           // République démocratique du Congo
        ];
    }

    function monnaieLongueursComptes(): array
    {
        return [6, 8];
    }

    // Ajoute les colonnes de réglage à exercices_periodes si elles manquent.
    function monnaieInstallerColonnes(PDO $pdo): void
    {
        $colonnes = $pdo->query("SELECT column_name FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'exercices_periodes'")->fetchAll(PDO::FETCH_COLUMN);
        if ($colonnes === []) {
            return; // table pas encore créée (page Exercices)
        }
        $colonnes = array_map('strtolower', $colonnes);
        if (!in_array('devise', $colonnes, true)) {
            $pdo->exec("ALTER TABLE exercices_periodes ADD COLUMN devise VARCHAR(3) NOT NULL DEFAULT 'GNF'");
        }
        if (!in_array('decimales', $colonnes, true)) {
            $pdo->exec('ALTER TABLE exercices_periodes ADD COLUMN decimales TINYINT UNSIGNED NOT NULL DEFAULT 0');
        }
        if (!in_array('longueur_comptes', $colonnes, true)) {
            $pdo->exec('ALTER TABLE exercices_periodes ADD COLUMN longueur_comptes TINYINT UNSIGNED NOT NULL DEFAULT 8');
        }
        if (!in_array('taux_tva', $colonnes, true)) {
            $pdo->exec('ALTER TABLE exercices_periodes ADD COLUMN taux_tva DECIMAL(5,2) NOT NULL DEFAULT 18.00');
        }
        if (!in_array('systeme', $colonnes, true)) {
            $pdo->exec("ALTER TABLE exercices_periodes ADD COLUMN systeme VARCHAR(10) NOT NULL DEFAULT 'normal'");
        }
    }

    // Colonnes de montants autrefois entières, passées en DECIMAL(18,2) pour les monnaies à décimales.
    function monnaieColonnesMontants(): array
    {
        return [
            'comptes_syscohada8' => ['debit', 'credit'],
            'comptes_syscohada' => ['debit', 'credit'],
            'amortissement_dotations' => ['montant'],
            'declarations_tva' => ['chiffre_affaires', 'tva_collectee', 'tva_deductible', 'credit_anterieur', 'tva_due', 'credit_a_reporter'],
            'rapprochement_pointages' => ['debit', 'credit'],
            'rapprochements_bancaires' => ['solde_releve', 'solde_comptable', 'debits_non_pointes', 'credits_non_pointes'],
        ];
    }

    // Convertit (une fois) les colonnes de montants entières en DECIMAL(18,2) ; les valeurs sont conservées.
    function monnaieMigrerMontants(PDO $pdo): void
    {
        $cle = 'montants_decimaux|' . (defined('BDD_NOM') ? BDD_NOM : '');
        if (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['monnaie_migration'] ?? '') === $cle) {
            return;
        }
        $verrou = false;
        try {
            $colonnes = $pdo->query("SELECT table_name, column_name, data_type, is_nullable, column_default
                FROM information_schema.columns WHERE table_schema = DATABASE()
                AND data_type IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint')")->fetchAll(PDO::FETCH_ASSOC);
            $aConvertir = [];
            foreach ($colonnes as $c) {
                $table = strtolower((string) ($c['table_name'] ?? $c['TABLE_NAME']));
                $colonne = strtolower((string) ($c['column_name'] ?? $c['COLUMN_NAME']));
                if (in_array($colonne, monnaieColonnesMontants()[$table] ?? [], true)) {
                    $aConvertir[$table][] = [
                        'nom' => $colonne,
                        'nul' => strtoupper((string) ($c['is_nullable'] ?? $c['IS_NULLABLE'])) === 'YES',
                        'defaut' => $c['column_default'] ?? $c['COLUMN_DEFAULT'] ?? null,
                    ];
                }
            }
            if ($aConvertir !== []) {
                $verrou = (int) $pdo->query("SELECT GET_LOCK('monnaie_migration', 30)")->fetchColumn() === 1;
                foreach ($aConvertir as $table => $liste) {
                    $modifs = [];
                    foreach ($liste as $col) {
                        $defaut = $col['defaut'];
                        $clauseDefaut = ($defaut === null || strtoupper((string) $defaut) === 'NULL')
                            ? ($col['nul'] ? ' DEFAULT NULL' : '')
                            : ' DEFAULT ' . (is_numeric(trim((string) $defaut, "'")) ? trim((string) $defaut, "'") : '0');
                        $modifs[] = 'MODIFY `' . $col['nom'] . '` DECIMAL(18,2) ' . ($col['nul'] ? 'NULL' : 'NOT NULL') . $clauseDefaut;
                    }
                    $pdo->exec('ALTER TABLE `' . $table . '` ' . implode(', ', $modifs));
                }
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['monnaie_migration'] = $cle;
            }
        } catch (Throwable $e) {
            error_log('Migration des montants en décimaux : ' . $e->getMessage());
        } finally {
            if ($verrou) {
                $pdo->query("SELECT RELEASE_LOCK('monnaie_migration')");
            }
        }
    }

    // Modifie la monnaie et la longueur des comptes d'un exercice non clôturé (pages Exercices et Paramètres).
    // Renvoie le message de confirmation ; lève une RuntimeException si le changement est refusé.
    function monnaieModifierReglages(PDO $pdo, int $id, string $devise, int $longueur): string
    {
        monnaieInstallerColonnes($pdo);
        $stmt = $pdo->prepare('SELECT * FROM exercices_periodes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $exercice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$exercice) {
            throw new RuntimeException('Exercice introuvable.');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM exercices_comptables WHERE exercice = :exercice');
        try {
            $stmt->execute([':exercice' => (int) $exercice['exercice']]);
            $cloture = (int) $stmt->fetchColumn() > 0;
        } catch (PDOException $e) {
            $cloture = false; // table des clôtures pas encore créée
        }
        if ($cloture) {
            throw new RuntimeException('Cet exercice est clôturé : ses réglages ne peuvent plus être modifiés.');
        }
        $devise = strtoupper(trim($devise));
        $monnaies = monnaieListe();
        if (!isset($monnaies[$devise])) {
            throw new RuntimeException('Choisissez la monnaie de tenue des comptes dans la liste.');
        }
        if (!in_array($longueur, monnaieLongueursComptes(), true)) {
            throw new RuntimeException('Choisissez la longueur des comptes : 6 ou 8 chiffres.');
        }
        $decimales = $monnaies[$devise][1];
        // Pas de perte de centimes : une monnaie sans décimales est refusée si des montants en ont.
        if ($decimales < (int) $exercice['decimales']) {
            $facteur = 10 ** $decimales;
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE date BETWEEN :debut AND :fin
                AND (ROUND(debit * :f1) <> debit * :f2 OR ROUND(credit * :f3) <> credit * :f4)');
            $stmt->execute([':debut' => $exercice['date_debut'], ':fin' => $exercice['date_fin'],
                ':f1' => $facteur, ':f2' => $facteur, ':f3' => $facteur, ':f4' => $facteur]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new RuntimeException('Des écritures de cet exercice ont des décimales : impossible de passer à une monnaie qui en a moins.');
            }
        }
        // Les sous-comptes déjà créés doivent avoir la nouvelle longueur.
        if ($longueur !== (int) $exercice['longueur_comptes']) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE sous_comptes = 1 AND LENGTH(TRIM(code)) <> :longueur');
            $stmt->execute([':longueur' => $longueur]);
            $autres = (int) $stmt->fetchColumn();
            // Tiers créés avec un collectif à 4 chiffres : leur compte (collectif + numéro) a aussi l'ancienne longueur.
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM plan_tiers WHERE CHAR_LENGTH(TRIM(compte_collectif)) = 4
                    AND CHAR_LENGTH(CONCAT(TRIM(compte_collectif), TRIM(numero_tiers))) <> :longueur");
                $stmt->execute([':longueur' => $longueur]);
                $autres += (int) $stmt->fetchColumn();
            } catch (PDOException $e) {
                // plan tiers pas encore créé
            }
            if ($autres > 0) {
                throw new RuntimeException($autres . ' sous-compte(s) ou compte(s) de tiers existent avec une autre longueur : supprimez-les avant de passer à ' . $longueur . ' chiffres.');
            }
        }
        $pdo->prepare('UPDATE exercices_periodes SET devise = :devise, decimales = :decimales, longueur_comptes = :longueur WHERE id = :id')
            ->execute([':devise' => $devise, ':decimales' => $decimales, ':longueur' => $longueur, ':id' => $id]);
        return 'Exercice « ' . $exercice['libelle'] . ' » : monnaie ' . $devise . ' (' . $monnaies[$devise][0] . ', '
            . ($decimales === 0 ? 'sans décimales' : $decimales . ' décimales') . '), comptes à ' . $longueur . ' chiffres.';
    }

    // Réglages en vigueur : ['devise' => 'GNF', 'libelle' => …, 'decimales' => 0, 'longueur' => 8].
    // Le premier appel avec une connexion les lit dans la base ; ensuite ils restent en mémoire.
    function dossierParametres(?PDO $pdo = null): array
    {
        static $parametres = null;
        if ($parametres !== null) {
            return $parametres;
        }
        $defaut = ['devise' => 'GNF', 'libelle' => 'Franc guinéen', 'decimales' => 0, 'longueur' => 8, 'tva' => 18.0, 'systeme' => 'normal', 'lu' => false];
        if ($pdo === null) {
            return $defaut; // pas encore de connexion : valeurs par défaut, sans les mémoriser
        }
        $parametres = ['lu' => true] + $defaut;
        monnaieMigrerMontants($pdo);
        try {
            $lire = static function () use ($pdo) {
                return $pdo->query("SELECT devise, decimales, longueur_comptes, taux_tva, systeme FROM exercices_periodes
                    ORDER BY (CURDATE() BETWEEN date_debut AND date_fin) DESC, (date_debut <= CURDATE()) DESC, date_debut DESC
                    LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            };
            try {
                $ligne = $lire();
            } catch (PDOException $e) {
                if ($e->getCode() !== '42S22') { // colonne inconnue : on installe puis on relit
                    throw $e;
                }
                monnaieInstallerColonnes($pdo);
                $ligne = $lire();
            }
            if (is_array($ligne)) {
                $devise = strtoupper(trim((string) $ligne['devise'])) ?: 'GNF';
                $liste = monnaieListe();
                $longueur = (int) $ligne['longueur_comptes'];
                $parametres = [
                    'devise' => $devise,
                    'libelle' => $liste[$devise][0] ?? $devise,
                    'decimales' => max(0, min(3, (int) $ligne['decimales'])),
                    'longueur' => in_array($longueur, monnaieLongueursComptes(), true) ? $longueur : 8,
                    'tva' => max(0.0, min(100.0, (float) $ligne['taux_tva'])),
                    'systeme' => $ligne['systeme'] === 'smt' ? 'smt' : 'normal',
                    'lu' => true,
                ];
            }
        } catch (Throwable $e) {
            // Table absente ou base indisponible : valeurs par défaut.
        }
        return $parametres;
    }

    // Systèmes comptables du SYSCOHADA proposés : normal, ou système minimal de trésorerie (SMT) réservé aux
    // très petites entités sous les seuils de chiffre d'affaires de l'Acte uniforme (art. 13 AUDCIF).
    function systemesComptables(): array
    {
        return [
            'normal' => 'Système normal',
            'smt' => 'Système minimal de trésorerie (SMT)',
        ];
    }

    // Système de l'exercice en vigueur : 'normal' ou 'smt'. Lit la base si la page ne l'a pas encore fait.
    function dossierSysteme(): string
    {
        $parametres = dossierParametres();
        if (empty($parametres['lu']) && defined('BDD_HOTE')) {
            try {
                $pdo = new PDO('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $parametres = dossierParametres($pdo);
            } catch (Throwable $e) {
                // base indisponible : système normal
            }
        }
        return ($parametres['systeme'] ?? 'normal') === 'smt' ? 'smt' : 'normal';
    }

    // Change le système comptable d'un exercice non clôturé.
    function systemeModifier(PDO $pdo, int $id, string $systeme): string
    {
        monnaieInstallerColonnes($pdo);
        $systemes = systemesComptables();
        if (!isset($systemes[$systeme])) {
            throw new RuntimeException('Choisissez le système comptable dans la liste.');
        }
        $stmt = $pdo->prepare('SELECT * FROM exercices_periodes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $exercice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$exercice) {
            throw new RuntimeException('Exercice introuvable.');
        }
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM exercices_comptables WHERE exercice = :exercice');
            $stmt->execute([':exercice' => (int) $exercice['exercice']]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new RuntimeException('Cet exercice est clôturé : son système comptable ne peut plus être modifié.');
            }
        } catch (PDOException $e) {
            // table des clôtures pas encore créée
        }
        $pdo->prepare('UPDATE exercices_periodes SET systeme = :systeme WHERE id = :id')
            ->execute([':systeme' => $systeme, ':id' => $id]);
        return 'Exercice « ' . $exercice['libelle'] . ' » : ' . $systemes[$systeme] . '.';
    }

    // Taux de TVA de l'exercice en vigueur (18 % par défaut).
    function tauxTvaDossier(): float
    {
        return (float) dossierParametres()['tva'];
    }

    // Affichage d'un taux : 18 → « 18 », 12,5 → « 12,5 ».
    function tauxTvaFormate(float $taux): string
    {
        return rtrim(rtrim(number_format($taux, 2, ',', ''), '0'), ',');
    }

    // Change le taux de TVA d'un exercice non clôturé. Si c'est l'exercice en vigueur, le taux proposé par défaut
    // dans la facturation suit.
    function tvaModifierTaux(PDO $pdo, int $id, $saisie): string
    {
        monnaieInstallerColonnes($pdo);
        $stmt = $pdo->prepare('SELECT * FROM exercices_periodes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $exercice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$exercice) {
            throw new RuntimeException('Exercice introuvable.');
        }
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM exercices_comptables WHERE exercice = :exercice');
            $stmt->execute([':exercice' => (int) $exercice['exercice']]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new RuntimeException('Cet exercice est clôturé : son taux de TVA ne peut plus être modifié.');
            }
        } catch (PDOException $e) {
            // table des clôtures pas encore créée
        }
        $texte = str_replace([',', ' '], ['.', ''], trim((string) $saisie));
        if ($texte === '' || !is_numeric($texte) || (float) $texte < 0 || (float) $texte > 100) {
            throw new RuntimeException('Le taux de TVA doit être un nombre entre 0 et 100.');
        }
        $taux = round((float) $texte, 2);
        $pdo->prepare('UPDATE exercices_periodes SET taux_tva = :taux WHERE id = :id')
            ->execute([':taux' => number_format($taux, 2, '.', ''), ':id' => $id]);
        $aujourdhui = date('Y-m-d');
        $enVigueur = $aujourdhui >= $exercice['date_debut'] && $aujourdhui <= $exercice['date_fin'];
        if ($enVigueur) {
            try {
                $pdo->prepare('UPDATE facturation_parametres SET taux_tva = :taux WHERE id = 1')
                    ->execute([':taux' => number_format($taux, 2, '.', '')]);
            } catch (PDOException $e) {
                // facturation pas encore paramétrée
            }
        }
        return 'Exercice « ' . $exercice['libelle'] . ' » : taux de TVA de ' . tauxTvaFormate($taux) . ' %.'
            . ($enVigueur ? ' C’est aussi le taux proposé par défaut dans la facturation.' : '');
    }

    function monnaieDecimales(): int
    {
        return dossierParametres()['decimales'];
    }

    function monnaieDevise(): string
    {
        return dossierParametres()['devise'];
    }

    // Arrondi d'un montant à la précision de la monnaie.
    function montantArrondi($valeur): float
    {
        return round((float) $valeur, monnaieDecimales());
    }

    // Affichage « 1 234 567,89 » (sans décimales pour une monnaie qui n'en a pas).
    function montantFormate($valeur, bool $videSiZero = false): string
    {
        $nombre = montantArrondi($valeur);
        if ($videSiZero && abs($nombre) < 0.0000001) {
            return '';
        }
        if (abs($nombre) < 0.0000001) {
            $nombre = 0.0; // évite « -0 »
        }
        return number_format($nombre, monnaieDecimales(), ',', ' ');
    }

    // Lecture d'un montant saisi (« 1 234,50 », « 1234.5 », « 1 234 ») ; null si invalide.
    function montantSaisi($texte): ?float
    {
        $texte = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim((string) $texte));
        if ($texte === '') {
            return null;
        }
        $texte = str_replace(',', '.', $texte);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $texte)) {
            return null;
        }
        return montantArrondi($texte);
    }

    // Pas de saisie pour les champs <input type="number"> (1, 0.01…).
    function montantPas(): string
    {
        $d = monnaieDecimales();
        return $d === 0 ? '1' : '0.' . str_repeat('0', $d - 1) . '1';
    }

    // Deux montants égaux à la précision de la monnaie.
    function montantsEgaux($a, $b): bool
    {
        return abs(montantArrondi($a) - montantArrondi($b)) < 0.0000001;
    }
}
