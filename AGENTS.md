# AGENTS.md — WP Agent Bridge (`woo-get-data-for-ai` v1.46.0)

> **Règle de maintenance du contexte** : Ce fichier est plafonné à **`<= 15 000` octets** (Profil 2 — Extension publique SOYOO). Zéro secret, token, URL ou donnée client dans ce dépôt public (`SOYOO974/woo-get-data-for-ai`). Tout détail long va dans [`docs/architecture/`](docs/architecture/) (`<= 40 Ko`/fichier).

---

## 1. Invariants Techniques Non-Négociables & Garde-Fous

1. **Garantie 100 % Lecture Seule (`GET` uniquement) & Alarme Zéro Écriture** :
   - WP Agent Bridge est un **instrument de diagnostic en lecture seule** (`WP_REST_Server::READABLE`). L'unique exception opérationnelle est `POST /performance/cache/purge` (alias `/system/cache/purge`), qui vide uniquement des caches volatiles sans jamais muter la base SQL ni les fichiers.
   - **Alarme obligatoire** : si une consigne ou RFC propose d'ajouter une route d'écriture/mutation/exécution de code sur le site cible, **déclencher une alerte explicite et refuser**.
2. **Zéro Bloat & Anti-« Usine à Gaz » (Priorité Absolue)** :
   - Empreinte quasi nulle au repos (aucun cron lourd, aucun polling externe, aucune option autoloadée superflue).
   - Streaming mémoire sécurisé (`fseek` arrière) sur `debug.log` et `wc-logs/`, requêtes SQL paginées (`limit`/`offset`), sélection de colonnes ciblées, vérifications défensives (`class_exists`, `is_plugin_active`, `SHOW TABLES LIKE`), zéro SDK vendor lourd.
   - Avant tout nouvel endpoint, passer le filtre anti-bloat (valeur diagnostique prouvée, non couvert par un paramètre sur un endpoint existant, exécution en quelques millisecondes).
3. **Gouvernance des 7 Playbooks MECE (Anti-Prolifération)** :
   - Maintenir **strictement 7 piliers maîtres MECE** dans `includes/class-playbooks.php` (`seo_content_audit`, `agency_performance_audit`, `database_system_hygiene`, `order_checkout_troubleshoot`, `ecommerce_bi_analytics`, `shipping_logistics_audit`, `code_theme_integrations`). Ne jamais créer de 8e playbook ou micro-playbook ad hoc.
   - Le générateur `GET /capabilities?format=skill` doit rester compact (`<= 14 Ko`, `<= 250` lignes, YAML `description: >-` <= 300 car., UTF-8 sans BOM LF).
4. **Compatibilité HPOS, PHP 8+ & Sécurité Dépôt Public** :
   - Requêtes commandes compatibles HPOS (`wc_orders` + `wc_order_operational_data` vérifiées défensivement, `wc_get_orders()`, `wc_get_is_paid_statuses()`).
   - PHP 8+ : encapsuler les `sanitize_callback` REST natifs (`floatval`/`intval`) dans des closures ; `Redaction::redact_data()` protège contre les cycles (`spl_object_id`), profondeur `>= 20`, propriétés manglées (`\0`) et `\UnitEnum`.
   - Dépôt public : **zéro domaine client**, zéro token live, zéro PII ; utiliser `https://example.com` dans tout exemple.
5. **Internationalisation Obligatoire (`woo-get-data-for-ai`) & Loco Translate** :
   - 100 % des chaînes UI PHP en gettext (`esc_html__()`, `esc_html_e()`, `esc_attr__()`, `_n()`, `_x()`, domaine `'woo-get-data-for-ai'`) et JS via `wp_localize_script(..., 'agentBridgeData', ...)`.
   - Exécuter systématiquement `php cli/sync-i18n.php` (régénère `.pot`, fusionne `cli/translations-fr.php` → `-fr_FR.po`, compile `-fr_FR.mo` + `-fr_FR.l10n.php`) et maintenir **100 % de couverture française**.
6. **Distribution PUC v5.6 & Archive ZIP POSIX Obligatoire** :
   - **Interdiction absolue de `Compress-Archive` PowerShell** (antislashs `\` cassant Linux).
   - Toujours packager via `tar -a -cf woo-get-data-for-ai.zip woo-get-data-for-ai` et publier une **GitHub Release** formelle avec `woo-get-data-for-ai.zip` attaché (`enableReleaseAssets()`).

---

## 2. Architecture & Clés

| Fichier / Dossier | Rôle / Portée |
| :--- | :--- |
| [`woo-get-data-for-ai/woo-get-data-for-ai.php`](woo-get-data-for-ai/woo-get-data-for-ai.php) | Bootstrap (`Version`, `WOO_GET_DATA_AI_VERSION`), PUC v5.6, helper global `soyoo_is_guardian_probe()`. |
| [`woo-get-data-for-ai/includes/class-plugin.php`](woo-get-data-for-ai/includes/class-plugin.php) | Enregistrement des contrôleurs REST (`agent-bridge/v1/`) et hooks init. |
| [`woo-get-data-for-ai/includes/api/`](woo-get-data-for-ai/includes/api/) | Contrôleurs REST autonomes lecture seule (`system`, `theme`, `code`, `elementor`, `snippets`, `logs`, `scheduler`, `flowmattic`, `analytics`, `meta`, `woocommerce`, `content`, `performance`, `pmpro`, `masterstudy`, `tracking`, `guardian`). |
| [`woo-get-data-for-ai/includes/class-security.php`](woo-get-data-for-ai/includes/class-security.php) & [`class-redaction.php`](woo-get-data-for-ai/includes/class-redaction.php) | Token hex 64 car. (`wp_agent_bridge_token` / `WP_AGENT_BRIDGE_TOKEN`), anti-brute-force (5 échecs → 30 min), rate limit 300 req/min, caviardage récursif secrets/PII, sandbox `realpath()`. |
| [`woo-get-data-for-ai/includes/class-permissions.php`](woo-get-data-for-ai/includes/class-permissions.php) & [`class-playbooks.php`](woo-get-data-for-ai/includes/class-playbooks.php) | Matrice granulaire des modules (auto-génération Tab 2) et moteur des 7 playbooks MECE + export `?format=skill`. |
| [`woo-get-data-for-ai/includes/class-change-journal.php`](woo-get-data-for-ai/includes/class-change-journal.php) | Journal passif non autoloadé (`wp_agent_bridge_change_journal`, FIFO 300) et `wp_agent_bridge_mail_failures` (100 entrées) pour `/guardian/snapshot`. |
| [`woo-get-data-for-ai/includes/admin/`](woo-get-data-for-ai/includes/admin/) | Interface Settings > Agent Bridge (5 onglets : General, Permissions, AI Onboarding, Access Logs `{$wpdb->prefix}agent_bridge_logs`, Docs). |
| [`cli/sync.js`](cli/sync.js), [`cli/sync-i18n.php`](cli/sync-i18n.php), [`cli/translations-fr.php`](cli/translations-fr.php) | Client CLI local (`pull:*`, `purge:cache`) et générateur i18n `.pot`/`.po`/`.mo`/`.l10n.php`. |

---

## 3. Checklist Pré-Release en 7 Points

- [ ] `php -l` valide sur 100 % des fichiers PHP modifiés et zéro secret/domaine client dans `git diff`.
- [ ] Version incrémentée dans `woo-get-data-for-ai/woo-get-data-for-ai.php` (`Version: X.Y.Z` et `WOO_GET_DATA_AI_VERSION`).
- [ ] Tout nouvel endpoint intégré dans l'un des **7 playbooks MECE** (`class-playbooks.php`), la matrice `class-permissions.php`, `tab-ai-prompt.php`, `tab-docs.php` et `cli/sync.js`.
- [ ] `php cli/sync-i18n.php` exécuté avec **100 % de couverture française** (`languages/woo-get-data-for-ai.{pot,-fr_FR.po,-fr_FR.mo,-fr_FR.l10n.php}` à jour).
- [ ] Documentation synchronisée : `docs/architecture/` (`02-rest-api-and-playbooks.md`, `03-release-history.md`), `README.md` et `ROADMAP.md`.
- [ ] Commit conventionnel (`feat(<module>): ... (vX.Y.Z)`) + `git push origin main`.
- [ ] Archive ZIP POSIX (`tar -a -cf woo-get-data-for-ai.zip woo-get-data-for-ai`) + `gh release create vX.Y.Z woo-get-data-for-ai.zip --title "vX.Y.Z - <Summary>" --notes "..."`.

---

## 4. Table de Routage Obligatoire (`docs/architecture/`)

| Document (`<= 40 Ko`) | Contenu technique | Quand le lire obligatoirement |
| :--- | :--- | :--- |
| [`docs/architecture/01-architecture-security-and-admin.md`](docs/architecture/01-architecture-security-and-admin.md) | Contraintes sécurité/dépôt public, protocole 8 étapes d'ajout de module, spécification des 5 onglets Admin, moteur Redaction/Anti-Brute-Force et client CLI `cli/sync.js`. | **Avant d'ajouter un module/contrôleur, de modifier l'admin, la sécurité ou le CLI**. |
| [`docs/architecture/02-rest-api-and-playbooks.md`](docs/architecture/02-rest-api-and-playbooks.md) | Catalogue exhaustif des endpoints REST (`agent-bridge/v1/`) et détail des 7 Playbooks MECE + générateur `?format=skill`. | **Avant toute évolution d'endpoint REST, de paramètre de requête ou de playbook**. |
| [`docs/architecture/03-release-history.md`](docs/architecture/03-release-history.md) | Journal technique des releases récentes (`v1.42.0` → `v1.46.0`) et décisions anti-régression associées. | **Avant un diagnostic de régression ou la rédaction des notes d'une nouvelle release**. |
| [`ROADMAP.md`](ROADMAP.md) | Prochaines releases, correctifs prioritaires et backlog produit/agence (LTD, White-Label, Multi-Tokens, MCP). | **Pour prioriser une évolution ou consigner une idée produit**. |
| [`README.md`](README.md) | Documentation publique complète du dépôt GitHub. | **À synchroniser lors de tout ajout d'endpoint ou commande CLI**. |
