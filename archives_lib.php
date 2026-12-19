<?php
// Archivage des exercices clôturés (AUDCIF : livres et pièces conservés 10 ans).
// À la clôture, les écritures de l'exercice et la balance sont figées dans un fichier ZIP, avec son empreinte
// SHA-256. L'archive est gardée en base (table archives_exercices) : elle ne peut être ni modifiée ni supprimée
// (déclencheurs), et l'on peut vérifier à tout moment que les écritures en base n'ont pas changé depuis.

if (!function_exists('archivesInstaller')) {
    function archivesInstaller(PDO $pdo): void
    {
        static $fait = false;
        if ($fait) {
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS archives_exercices (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            exercice SMALLINT UNSIGNED NOT NULL,
            date_debut DATE NOT NULL,
            date_fin DATE NOT NULL,
            nom_fichier VARCHAR(120) NOT NULL,
            taille INT UNSIGNED NOT NULL,
            empreinte_archive CHAR(64) NOT NULL,
            empreinte_ecritures CHAR(64) NOT NULL,
            nb_lignes INT UNSIGNED NOT NULL,
            total_debit DECIMAL(18,2) NOT NULL,
            total_credit DECIMAL(18,2) NOT NULL,
            contenu LONGBLOB NOT NULL,
            utilisateur_id BIGINT UNSIGNED NULL,
            utilisateur_nom VARCHAR(150) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_archive_exercice (exercice)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Archives intangibles : ni modification ni suppression, même par une requête directe.
        $existants = $pdo->query("SELECT trigger_name FROM information_schema.triggers
            WHERE trigger_schema = DATABASE() AND event_object_table = 'archives_exercices'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('archives_exercices_interdire_modification', $existants, true)) {
            $pdo->exec("CREATE TRIGGER archives_exercices_interdire_modification BEFORE UPDATE ON archives_exercices
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Archive comptable : modification interdite'");
        }
        if (!in_array('archives_exercices_interdire_suppression', $existants, true)) {
            $pdo->exec("CREATE TRIGGER archives_exercices_interdire_suppression BEFORE DELETE ON archives_exercices
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Archive comptable : suppression interdite'");
        }
        $fait = true;
    }

    // Période d'un exercice clôturé : début défini dans « Créer un exercice » (sinon 1er janvier), fin = date de clôture.
    function archivePeriode(PDO $pdo, int $exercice): ?array
    {
        $stmt = $pdo->prepare('SELECT date_cloture FROM exercices_comptables WHERE exercice = :exercice');
        $stmt->execute([':exercice' => $exercice]);
        $fin = $stmt->fetchColumn();
        if (!$fin) {
            return null;
        }
        $debut = sprintf('%04d-01-01', $exercice);
        try {
            $stmt = $pdo->prepare('SELECT date_debut FROM exercices_periodes WHERE exercice = :exercice');
            $stmt->execute([':exercice' => $exercice]);
            $debut = (string) ($stmt->fetchColumn() ?: $debut);
        } catch (PDOException $e) {
            // aucun exercice défini : année civile
        }
        return ['debut' => $debut, 'fin' => (string) $fin];
    }

    function archiveCsvLigne(array $valeurs): string
    {
        return implode(';', array_map(static function ($valeur): string {
            $texte = str_replace(["\r\n", "\r", "\n"], ' ', (string) $valeur);
            return preg_match('/[;"]/', $texte) ? '"' . str_replace('"', '""', $texte) . '"' : $texte;
        }, $valeurs)) . "\r\n";
    }

    function archiveMontant($valeur): string
    {
        return number_format((float) $valeur, 2, ',', '');
    }

    function archiveDate(?string $date): string
    {
        return $date ? date('d/m/Y', strtotime($date)) : '';
    }

    // Écritures de la période, dans un ordre fixe : le même fichier est reproduit tant que rien n'a changé.
    function archiveEcritures(PDO $pdo, string $debut, string $fin): array
    {
        $stmt = $pdo->prepare("SELECT id, date, code_journal, type_journal, piece, compte, intitule_compte, libelle_piece,
                debit, credit, compte_collectif_tiers, numero_tiers
            FROM comptes_syscohada8
            WHERE date BETWEEN :debut AND :fin AND compte > 0 AND piece <> 0
              AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)
            ORDER BY date, piece, id");
        $stmt->execute([':debut' => $debut, ':fin' => $fin]);
        $lignes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $csv = "\xEF\xBB\xBF" . archiveCsvLigne(['N° ligne', 'Date', 'Code journal', 'Journal', 'N° pièce', 'Compte',
            'Intitulé du compte', 'Libellé', 'Débit', 'Crédit', 'Compte collectif tiers', 'N° tiers']);
        $debit = 0.0;
        $credit = 0.0;
        $balance = [];
        foreach ($lignes as $ligne) {
            $csv .= archiveCsvLigne([$ligne['id'], archiveDate($ligne['date']), $ligne['code_journal'], $ligne['type_journal'],
                $ligne['piece'], $ligne['compte'], $ligne['intitule_compte'], $ligne['libelle_piece'],
                archiveMontant($ligne['debit']), archiveMontant($ligne['credit']),
                $ligne['compte_collectif_tiers'], $ligne['numero_tiers']]);
            $debit += (float) $ligne['debit'];
            $credit += (float) $ligne['credit'];
            $code = (string) $ligne['compte'];
            $balance[$code]['intitule'] = $balance[$code]['intitule'] ?? (string) $ligne['intitule_compte'];
            $balance[$code]['d'] = ($balance[$code]['d'] ?? 0) + (float) $ligne['debit'];
            $balance[$code]['c'] = ($balance[$code]['c'] ?? 0) + (float) $ligne['credit'];
        }
        ksort($balance, SORT_STRING);
        return ['csv' => $csv, 'nb' => count($lignes), 'debit' => round($debit, 2), 'credit' => round($credit, 2), 'balance' => $balance];
    }

    function archiveBalanceCsv(array $balance): string
    {
        $csv = "\xEF\xBB\xBF" . archiveCsvLigne(['Compte', 'Intitulé', 'Total débit', 'Total crédit', 'Solde débiteur', 'Solde créditeur']);
        foreach ($balance as $code => $ligne) {
            $solde = round($ligne['d'] - $ligne['c'], 2);
            $csv .= archiveCsvLigne([$code, $ligne['intitule'], archiveMontant($ligne['d']), archiveMontant($ligne['c']),
                $solde > 0 ? archiveMontant($solde) : '', $solde < 0 ? archiveMontant(-$solde) : '']);
        }
        return $csv;
    }

    // ZIP sans compression (aucune extension PHP requise), noms de fichiers en UTF-8.
    function archiveZip(array $fichiers, int $horodatage): string
    {
        $heure = (int) date('H', $horodatage) << 11 | (int) date('i', $horodatage) << 5 | intdiv((int) date('s', $horodatage), 2);
        $jour = ((int) date('Y', $horodatage) - 1980) << 9 | (int) date('n', $horodatage) << 5 | (int) date('j', $horodatage);
        $donnees = '';
        $repertoire = '';
        foreach ($fichiers as $nom => $contenu) {
            $crc = crc32($contenu);
            $taille = strlen($contenu);
            $position = strlen($donnees);
            $donnees .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $heure, $jour, $crc, $taille, $taille, strlen($nom), 0) . $nom . $contenu;
            $repertoire .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $heure, $jour, $crc, $taille, $taille,
                strlen($nom), 0, 0, 0, 0, 0, $position) . $nom;
        }
        return $donnees . $repertoire . pack('VvvvvVVv', 0x06054b50, 0, 0, count($fichiers), count($fichiers),
            strlen($repertoire), strlen($donnees), 0);
    }

    function archiveExiste(PDO $pdo, int $exercice): bool
    {
        archivesInstaller($pdo);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM archives_exercices WHERE exercice = :exercice');
        $stmt->execute([':exercice' => $exercice]);
        return (int) $stmt->fetchColumn() > 0;
    }

    // Crée l'archive d'un exercice clôturé. Retourne le message de confirmation.
    function archiveCreer(PDO $pdo, int $exercice): string
    {
        archivesInstaller($pdo);
        $periode = archivePeriode($pdo, $exercice);
        if ($periode === null) {
            throw new RuntimeException('L’exercice ' . $exercice . ' n’est pas clôturé : il ne peut pas encore être archivé.');
        }
        if (archiveExiste($pdo, $exercice)) {
            throw new RuntimeException('L’exercice ' . $exercice . ' est déjà archivé.');
        }

        $ecritures = archiveEcritures($pdo, $periode['debut'], $periode['fin']);
        $balanceCsv = archiveBalanceCsv($ecritures['balance']);
        $empreinteEcritures = hash('sha256', $ecritures['csv']);
        $entite = [];
        try {
            $entite = $pdo->query('SELECT denomination, identifiant_fiscal, rccm FROM entite_identification WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            // identification de l'entité pas encore saisie
        }
        $devise = monnaieDevise();
        try {
            $stmt = $pdo->prepare('SELECT devise FROM exercices_periodes WHERE exercice = :exercice');
            $stmt->execute([':exercice' => $exercice]);
            $devise = (string) ($stmt->fetchColumn() ?: $devise);
        } catch (PDOException $e) {
            // aucun exercice défini : monnaie en vigueur
        }
        $maintenant = time();
        $utilisateur = (string) ($_SESSION['utilisateur_nom'] ?? '');
        $manifeste = "ARCHIVE COMPTABLE DE L'EXERCICE " . $exercice . "\r\n"
            . str_repeat('=', 40) . "\r\n"
            . 'Entité : ' . ($entite['denomination'] ?? '') . "\r\n"
            . 'Identifiant fiscal (NIF) : ' . ($entite['identifiant_fiscal'] ?? '') . "\r\n"
            . 'RCCM : ' . ($entite['rccm'] ?? '') . "\r\n"
            . 'Période : du ' . archiveDate($periode['debut']) . ' au ' . archiveDate($periode['fin']) . "\r\n"
            . 'Monnaie : ' . $devise . "\r\n"
            . 'Archive créée le ' . date('d/m/Y à H:i:s', $maintenant) . ($utilisateur !== '' ? ' par ' . $utilisateur : '') . "\r\n\r\n"
            . 'Lignes d’écritures : ' . $ecritures['nb'] . "\r\n"
            . 'Total débit : ' . archiveMontant($ecritures['debit']) . "\r\n"
            . 'Total crédit : ' . archiveMontant($ecritures['credit']) . "\r\n\r\n"
            . "Empreintes SHA-256 des fichiers :\r\n"
            . '  ecritures.csv : ' . $empreinteEcritures . "\r\n"
            . '  balance.csv   : ' . hash('sha256', $balanceCsv) . "\r\n\r\n"
            . "À conserver 10 ans (Acte uniforme OHADA relatif au droit comptable et à l'information financière).\r\n"
            . "Pour vérifier un fichier : calculer son empreinte SHA-256 et la comparer à celle ci-dessus\r\n"
            . "(Windows : certutil -hashfile ecritures.csv SHA256 ; Linux : sha256sum ecritures.csv).\r\n";
        $zip = archiveZip(['LISEZMOI.txt' => $manifeste, 'ecritures.csv' => $ecritures['csv'], 'balance.csv' => $balanceCsv], $maintenant);
        $nomFichier = 'archive_exercice_' . $exercice . '.zip';

        $pdo->prepare('INSERT INTO archives_exercices (exercice, date_debut, date_fin, nom_fichier, taille, empreinte_archive,
                empreinte_ecritures, nb_lignes, total_debit, total_credit, contenu, utilisateur_id, utilisateur_nom)
            VALUES (:exercice, :debut, :fin, :nom, :taille, :empreinte, :empreinte_ecritures, :nb, :debit, :credit, :contenu, :uid, :unom)')
            ->execute([
                ':exercice' => $exercice, ':debut' => $periode['debut'], ':fin' => $periode['fin'], ':nom' => $nomFichier,
                ':taille' => strlen($zip), ':empreinte' => hash('sha256', $zip), ':empreinte_ecritures' => $empreinteEcritures,
                ':nb' => $ecritures['nb'], ':debit' => number_format($ecritures['debit'], 2, '.', ''),
                ':credit' => number_format($ecritures['credit'], 2, '.', ''), ':contenu' => $zip,
                ':uid' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null, ':unom' => mb_substr($utilisateur, 0, 150),
            ]);
        if (function_exists('auditerEvenement')) {
            auditerEvenement($pdo, 'ARCHIVE_EXERCICE', 'Archive de l’exercice ' . $exercice . ' : ' . $ecritures['nb']
                . ' lignes, empreinte ' . hash('sha256', $zip), ['exercice' => $exercice]);
        }
        return 'Archive de l’exercice ' . $exercice . ' créée : ' . $ecritures['nb'] . ' lignes d’écritures, à conserver 10 ans.';
    }

    // Contrôle : le fichier archivé est intact, et les écritures en base sont restées identiques.
    function archiveVerifier(PDO $pdo, array $archive): array
    {
        $fichierIntact = hash_equals((string) $archive['empreinte_archive'], hash('sha256', (string) $archive['contenu']));
        $actuelles = archiveEcritures($pdo, (string) $archive['date_debut'], (string) $archive['date_fin']);
        $ecrituresIdentiques = hash_equals((string) $archive['empreinte_ecritures'], hash('sha256', $actuelles['csv']));
        return ['fichier' => $fichierIntact, 'ecritures' => $ecrituresIdentiques];
    }
}
