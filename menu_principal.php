<?php
// En système minimal de trésorerie (SMT), seules les pages utiles au SMT apparaissent dans le menu.
$menuSmt = function_exists('dossierSysteme') && dossierSysteme() === 'smt';
?>
<nav class="menu-principal" aria-label="Menu principal">
    <button type="button" class="menu-bascule" aria-expanded="false" aria-controls="menu-principal-liste">
        <span class="menu-bascule-icone" aria-hidden="true"></span>Menu
    </button>
    <ul id="menu-principal-liste">
        <li>
            <a href="#">Traitement</a>
            <ul>
                <li><a href="tableau.php">Tableau de bord</a></li>
                <?php if (!$menuSmt): ?><li><a href="java2.php">Saisir une pièce</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="saisie_journal.php">Saisie du journal</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="facturation.php">Facturation</a></li><?php endif; ?>
                <li><a href="recettes_depenses.php">Recettes et dépenses</a></li>
                <li><a href="gestion_tva.php">Gestion de la TVA</a></li>
                <?php if (!$menuSmt): ?><li><a href="tri_journal.php">Journaux</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="lettrage.php">Lettrage</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="java4.php">Créer un journal</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="gestion_budgetaire.php">Gestion budgétaire</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="gestion_analityque.php">Analytique</a></li><?php endif; ?>
                <li><a href="fin_exercice.php">Fin d’exercice</a></li>
                <li><a href="exercices.php">Créer un exercice</a></li>
            </ul>
        </li>
        <li>
            <a href="#">États</a>
            <ul>
                <?php if (!$menuSmt): ?><li><a href="bilan_java.php">Bilan</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="goyave4.php">Balance des comptes</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="balance_auxilliaire.php">Balance auxiliaire</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="Livre_tiers.php">Livre des tiers</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="grand_livre.php">Grand livre des comptes</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="resultat.php">Compte de résultat</a></li><?php endif; ?>
                <li><a href="etats_smt.php">Système minimal de trésorerie</a></li>
                <?php if (!$menuSmt): ?><li><a href="regularisation.php">Régularisation</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="amortissements.php">Amortissements</a></li><?php endif; ?>
                <?php if (!$menuSmt): ?><li><a href="balance_agee.php">Balance âgée</a></li><?php endif; ?>
                <li><a href="gestion_tresorerie.php">Gestion de la trésorerie</a></li>
                <li><a href="rapprochement_bancaire.php">Rapprochement bancaire</a></li>
                <?php if (!$menuSmt): ?><li><a href="cloture_journaux.php">Clôture des journaux</a></li><?php endif; ?>
            </ul>
        </li>
        <li>
            <a href="#">Édition</a>
            <ul>
                <?php if (!$menuSmt): ?><li><a href="etats_financiers.php">États financiers</a></li><?php endif; ?>
                <?php if ($menuSmt): ?><li><a href="etats_financiers_smt.php">États financiers SMT</a></li><?php endif; ?>
                <li><a href="archives_exercices.php">Archives des exercices</a></li>
                <?php if (!$menuSmt): ?><li><a href="gestion_stock.php">Gestion des stocks</a></li><?php endif; ?>
            </ul>
        </li>
        <?php if (!$menuSmt): ?>
        <li>
            <a href="#">Comptes</a>
            <ul>
                <li><a href="sous_comptes.php">Ajouter un sous-compte</a></li>
                <li><a href="comptes_syscohada.php">Plan SYSCOHADA</a></li>
                <li><a href="plan_tiers.php">Plan tiers</a></li>
            </ul>
        </li>
        <?php endif; ?>
        <li>
            <a href="#">Paramètres</a>
            <ul>
                <li><a href="parametres_monnaie.php">Monnaie</a></li>
                <li><a href="parametres_comptes.php">Longueur des comptes</a></li>
                <li><a href="parametres_tva.php">Taux de TVA</a></li>
                <li><a href="parametres_systeme.php">Système comptable</a></li>
            </ul>
        </li>
    </ul>
</nav>
<script>
(function () {
    var nav = document.currentScript.previousElementSibling;
    if (!nav || !nav.classList.contains('menu-principal')) return;
    var bouton = nav.querySelector('.menu-bascule');
    // Bouton « Menu » (téléphone) : ouvre ou ferme la liste.
    bouton.addEventListener('click', function () {
        var ouvert = nav.classList.toggle('menu-ouvert');
        bouton.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    });
    // Rubriques (Traitement, États…) : au toucher, on ouvre/ferme le sous-menu
    // au lieu de suivre le lien « # ».
    nav.querySelectorAll('#menu-principal-liste > li > a').forEach(function (lien) {
        var sousMenu = lien.nextElementSibling;
        if (!sousMenu || lien.getAttribute('href') !== '#') return;
        lien.setAttribute('aria-haspopup', 'true');
        lien.addEventListener('click', function (e) {
            e.preventDefault();
            var li = lien.parentElement;
            var ouvrir = !li.classList.contains('sous-menu-ouvert');
            nav.querySelectorAll('.sous-menu-ouvert').forEach(function (autre) { autre.classList.remove('sous-menu-ouvert'); });
            if (ouvrir) li.classList.add('sous-menu-ouvert');
        });
    });
    // Toucher en dehors du menu : on referme les sous-menus.
    document.addEventListener('click', function (e) {
        if (!nav.contains(e.target)) {
            nav.querySelectorAll('.sous-menu-ouvert').forEach(function (li) { li.classList.remove('sous-menu-ouvert'); });
        }
    });
})();

// Barre latérale de gauche (toutes les pages) : logo et raccourcis vers les pages importantes.
document.addEventListener('DOMContentLoaded', function () {
    if (document.querySelector('.barre-laterale')) return;
    var barre = document.createElement('aside');
    barre.className = 'barre-laterale';
    barre.setAttribute('aria-label', 'Raccourcis');
    var trait = 'fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"';
    var icone = function (contenu) { return '<svg viewBox="0 0 24 24" ' + trait + ' aria-hidden="true">' + contenu + '</svg>'; };
    var raccourcis = [
        ['java2.php', 'Saisir une pièce', icone('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M12 11v6M9 14h6"/>')],
        ['saisie_journal.php', 'Saisie du journal', icone('<path d="M4 5h11M4 10h7M4 15h5"/><path d="M14.5 19.5 20 14a2 2 0 0 0-2.8-2.8l-5.5 5.5L11 20z"/>')],
        ['facturation.php', 'Facturation', icone('<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h3"/>')],
        ['tri_journal.php', 'Journaux', icone('<path d="M12 6c-2-1.5-5-2-8-1.5V19c3-.5 6 0 8 1.5 2-1.5 5-2 8-1.5V4.5C17 4 14 4.5 12 6z"/><path d="M12 6v14.5"/>')],
        ['goyave4.php', 'Balance des comptes', icone('<path d="M12 4v16M7 20h10"/><path d="M5 7h14"/><path d="M5 7 2.5 13a3 3 0 0 0 5 0z"/><path d="M19 7l-2.5 6a3 3 0 0 0 5 0z"/>')],
        ['grand_livre.php', 'Grand livre', icone('<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/><path d="M9 8h6"/>')],
        ['Livre_tiers.php', 'Livre des tiers', icone('<circle cx="9" cy="8" r="3"/><path d="M3.5 19a5.5 5.5 0 0 1 11 0"/><circle cx="17" cy="9" r="2.3"/><path d="M16 14a4.5 4.5 0 0 1 5 4.5"/>')],
        ['bilan_java.php', 'Bilan', icone('<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M12 4v16M6 9h3M15 9h3M6 13h3M15 13h3"/>')],
        ['etats_financiers.php', 'États financiers', icone('<path d="M4 20V4"/><path d="M4 20h16"/><rect x="7" y="12" width="3" height="5" rx=".6"/><rect x="12" y="8" width="3" height="9" rx=".6"/><rect x="17" y="5" width="3" height="12" rx=".6"/>')]
    ];
    if (<?php echo $menuSmt ? 'true' : 'false'; ?>) {
        raccourcis = [
            ['recettes_depenses.php', 'Recettes et dépenses', icone('<path d="M4 7h13l-3-3M20 17H7l3 3"/>')],
            ['etats_smt.php', 'Système minimal de trésorerie', icone('<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/><path d="M7 15h4"/>')],
            ['gestion_tresorerie.php', 'Gestion de la trésorerie', icone('<path d="M4 20V4"/><path d="M4 20h16"/><path d="M7 15l4-4 3 3 5-6"/>')],
            ['etats_financiers_smt.php', 'États financiers SMT', icone('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/>')]
        ];
    }
    var pageActuelle = (location.pathname.split('/').pop() || '').toLowerCase();
    var html = '<a class="barre-logo" href="tableau.php" data-titre="Tableau de bord" aria-label="Tableau de bord">'
        + '<svg viewBox="0 0 40 40" aria-hidden="true"><defs><linearGradient id="barreLogoFond" x1="0" y1="0" x2="1" y2="1">'
        + '<stop offset="0" stop-color="#f6a23c"/><stop offset="1" stop-color="#d9690b"/></linearGradient></defs>'
        + '<rect width="40" height="40" rx="10" fill="url(#barreLogoFond)"/>'
        + '<rect x="9" y="21" width="5" height="10" rx="1.2" fill="#fff" opacity=".75"/>'
        + '<rect x="17.5" y="15" width="5" height="16" rx="1.2" fill="#fff" opacity=".88"/>'
        + '<rect x="26" y="9" width="5" height="22" rx="1.2" fill="#fff"/>'
        + '<path d="M8 17.5 16 12l6 3.5 10-7" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'
        + '</svg></a><span class="barre-separateur"></span>';
    raccourcis.forEach(function (r) {
        var actif = r[0].toLowerCase() === pageActuelle ? ' actif' : '';
        html += '<a class="barre-lien' + actif + '" href="' + r[0] + '" data-titre="' + r[1] + '" aria-label="' + r[1] + '">' + r[2] + '</a>';
    });
    barre.innerHTML = html;
    document.body.insertBefore(barre, document.body.firstChild);
    document.body.classList.add('avec-barre-laterale');
    // La barre commence sous la barre de menu et sous le bandeau du titre (qui gardent toute la largeur),
    // et remonte en haut de l'écran quand on fait défiler la page.
    var menuHaut = document.querySelector('.menu-principal');
    var bandeaux = [];
    if (menuHaut) {
        bandeaux.push(menuHaut);
        var titre = document.querySelector('.oiseau6');
        if (titre && Math.abs(titre.getBoundingClientRect().top - menuHaut.getBoundingClientRect().bottom) < 6) {
            bandeaux.push(titre);
        }
    }
    bandeaux.forEach(function (element) { element.classList.add('pleine-largeur'); });
    var placerBarre = function () {
        var dernier = bandeaux[bandeaux.length - 1];
        barre.style.top = dernier ? Math.max(0, dernier.getBoundingClientRect().bottom) + 'px' : '0px';
    };
    placerBarre();
    window.addEventListener('scroll', placerBarre, { passive: true });
    window.addEventListener('resize', placerBarre);
    window.addEventListener('load', placerBarre);
});
</script>
<script src="export_tableaux.js?v=<?= filemtime(__DIR__ . '/export_tableaux.js') ?>" data-jeton="<?= htmlspecialchars((string) ($_SESSION['csrf_auth'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></script>
