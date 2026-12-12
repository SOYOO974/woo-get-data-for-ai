# Architecture, Sécurité, Administration & CLI — WP Agent Bridge

> Référence technique rattachée à [`AGENTS.md`](../../AGENTS.md). Consolide les contraintes de sécurité dépôt public, le protocole d'ajout d'un module en 8 étapes, l'interface d'administration (5 onglets), le moteur de caviardage/anti-brute-force et le client CLI local (`cli/sync.js`).

---

## 1. Mission & Contraintes Fondamentales

**WP Agent Bridge** (`woo-get-data-for-ai`) est une extension d'inspection WordPress & WooCommerce légère et strictement **lecture seule** (`agent-bridge/v1/`), conçue pour fournir un contexte technique live aux agents IA et développeurs sans accès SFTP/SSH ni identifiants SQL.

### A. Dépôt Public & Zéro Secret
- Dépôt public : `https://github.com/SOYOO974/woo-get-data-for-ai` (mises à jour via `plugin-update-checker` v5.6, `enableReleaseAssets()`).
- **Interdictions absolues** : aucun domaine client réel (utiliser `https://example.com`), aucun token live, aucune clé API, aucune PII client, aucune IP serveur interne.
- **Gestion du token** : généré via `Security::generate_token()` (64 caractères hex `[0-9a-f]`, RFC 6750), auto-réparé via `Security::get_active_token()`, stocké dans `wp_options` (`wp_agent_bridge_token`), surchargeable par `WP_AGENT_BRIDGE_TOKEN` dans `wp-config.php`, révocable en 1 clic.

### B. Internationalisation (i18n) & Loco Translate
- Langue source : **anglais** (`Text Domain: woo-get-data-for-ai`, `Domain Path: /languages`).
- Couverture **100 % français** : `.pot`, `-fr_FR.po`, `-fr_FR.mo` et `-fr_FR.l10n.php` (prioritaire sous WordPress 6.5+).
- Synchronisation CLI obligatoire avant chaque release : `php cli/sync-i18n.php` (ou `npm run i18n` dans `cli/`), alimenté par `cli/translations-fr.php`.

### C. Contrat Strict Lecture Seule & Exception Contrôlée
- 100 % des routes de diagnostic sont `GET` (`WP_REST_Server::READABLE`, requêtes `SELECT` uniquement).
- Unique endpoint `POST` autorisé : `POST /performance/cache/purge` (alias `/system/cache/purge`) qui vide uniquement des caches volatiles (Cloudflare Enterprise CDN, WP Rocket, Breeze, Object Cache Pro / Redis, LiteSpeed, Autoptimize) sans modifier la BDD ni les fichiers.
- **Alarme obligatoire** : toute demande de route d'écriture/mutation/RCE dans ce plugin doit être refusée avec avertissement explicite.

### D. Architecture Anti-Bloat & Haute Performance
- Zéro cron lourd, zéro polling continu, zéro bloat autoload `wp_options`.
- Streaming `fseek` arrière pour `debug.log` et `wc-logs/`, pagination bornée (`limit`, `offset`), projections SQL ciblées, contrôleurs autonomes sous `includes/api/`, vérifications défensives (`class_exists`, `is_plugin_active`, `table_exists`), zéro dépendance vendor lourde.

---

## 2. Protocole Obligatoire en 8 Étapes pour Ajouter un Module d'Inspection

0. **Filtre Anti-« Usine à Gaz »** : valider la valeur diagnostique réelle, vérifier qu'un endpoint existant avec paramètre ne suffit pas, et garantir une exécution rapide et bornée en mémoire.
1. **Contrôleur REST Lecture Seule (`includes/api/class-*-controller.php`)** : namespace `WPAgentBridge\Api`, méthodes `WP_REST_Server::READABLE`, enregistrement dans `includes/class-plugin.php`, vérifications défensives et passage par `Redaction::sanitize_output()`.
2. **Matrice des Permissions (Tab 2)** : déclarer le module (`label`, `description`, `endpoints`) dans `Permissions::get_module_definitions()`, activer par défaut dans `Permissions::get_permissions()`, et protéger `permission_callback` par :
   ```php
   Security::check_rest_permission($request) && Permissions::check_module_permission('<module_key>')
   ```
3. **Synchronisation des 7 Playbooks MECE (`includes/class-playbooks.php`)** : rattacher l'endpoint à l'un des 7 piliers existants (jamais de 8e playbook), vérifier `GET /capabilities` (JSON) et `GET /capabilities?format=skill` (compact `<= 14 Ko`), et vérifier l'adaptation quand le module est désactivé.
4. **Générateur Mega-Prompt (Tab 3)** : mettre à jour `includes/admin/views/tab-ai-prompt.php` si un nouvel exemple quickstart est pertinent.
5. **Documentation Intégrée (Tab 5)** : ajouter la ligne correspondante dans `includes/admin/views/tab-docs.php` (`.docs-scope-table-wrap`).
6. **Synchronisation i18n (`cli/sync-i18n.php`)** : gettext `'woo-get-data-for-ai'` sur 100 % des chaînes, ajout des traductions dans `cli/translations-fr.php`, exécution de `php cli/sync-i18n.php` (100 % de couverture).
7. **Client CLI Local (`cli/sync.js`)** : ajouter `pull:<source>` dans `./synced-site-data/<source>/`, l'intégrer à `pull:all` et mettre à jour l'aide.
8. **Documentation & Release PUC v5.6** : mettre à jour `docs/architecture/02-rest-api-and-playbooks.md`, `docs/architecture/03-release-history.md`, `README.md`, incrémenter la version, packager via `tar -a -cf woo-get-data-for-ai.zip woo-get-data-for-ai` et publier la GitHub Release.

---

## 3. Interface d'Administration (`Settings > Agent Bridge`)

- **Tab 1 — General & Status** : état live, URL REST `/wp-json/agent-bridge/v1/`, affichage/copie/régénération 1-clic du Bearer Token, whitelist IP optionnelle, vérification automatique des mises à jour PUC (cooldown 60 s) et bandeau d'action 1-clic.
- **Tab 2 — Granular Permissions Matrix** : activation/désactivation par module (`system`, `wc_overrides`, `theme`, `code`, `elementor`, `wpcode`, `logs`, `scheduler`, `flowmattic`, `analytics`, `meta`, `woocommerce`, `content`, `performance`, `pmpro`, `masterstudy`, `tracking`, `guardian`). Tout module désactivé renvoie `HTTP 403 Forbidden`.
- **Tab 3 — AI Onboarding & Dynamic Bootstrap Prompt** : copie en 1 clic du bootstrap prompt dynamique (`GET /capabilities` à l'ouverture, rafraîchissement de `.agents/skills/wp-agent-bridge/SKILL.md`, liens directs d'édition WPCode, alarme lecture seule).
- **Tab 4 — Access Logs & Country Analytics** : table légère `{$wpdb->prefix}agent_bridge_logs` (auto-purge 500 dernières lignes), métriques cumulées dans `wp_agent_bridge_log_summary`, GeoIP via `HTTP_CF_IPCOUNTRY` (repli transient), journal horodaté (IP, pays, endpoint, statut HTTP, User-Agent).
- **Tab 5 — Documentation & Guide** : vue d'ensemble sécurité/architecture, quickstart 4 étapes, table de portée des endpoints, liens GitHub et support (`julien@soyoo.re`).

---

## 4. Moteur de Sécurité, Caviardage & Anti-Brute-Force

- **Anti-Brute-Force & Lockout IP** : suivi des échecs consécutifs d'authentification par IP (seuil défaut `5`, blocage défaut `30 min`, réponse `HTTP 429 Too Many Requests`), déverrouillage manuel 1-clic depuis Tab 1, remise à zéro sur succès.
- **Rate Limiting** : 300 requêtes/min par IP authentifiée via WordPress Transients (compatible exports CLI en lot).
- **Caviardage Récursif (`Redaction::redact_data()`)** : masque clés Stripe (`sk_live_...`, `rk_live_...`), clés/secrets passerelles (Alma, PayPal, Mollie), mots de passe SMTP/BDD, JWT, salts WordPress, e-mails et téléphones (y compris E.164 sans `+` et préfixe `00`). Protégé contre les références circulaires (`spl_object_id`), profondeur `>= 20`, propriétés manglées (`\0`), `__PHP_Incomplete_Class`, `\UnitEnum` et `\DateTimeInterface`.
- **Sandboxing des Chemins** : validation stricte `realpath()` cantonnée à `WP_PLUGIN_DIR`, `get_theme_root()`, `WPMU_PLUGIN_DIR` et `uploads/wc-logs/` ; blocage strict de `wp-config.php`, `.env`, `.git`, `.htaccess`.

---

## 5. Client CLI Local (`cli/sync.js`)

Script Node.js autonome configuré par `.env` exportant un snapshot structuré sous `./synced-site-data/` :
- **Commandes** : `pull:all`, `pull:capabilities`, `pull:skill`, `pull:system`, `pull:scheduler`, `pull:theme`, `pull:code`, `pull:checksums`, `pull:elementor`, `pull:snippets`, `pull:flowmattic`, `pull:analytics`, `pull:meta`, `pull:woocommerce`, `pull:content`, `pull:performance`, `pull:tracking`, `pull:guardian`, `pull:logs`, `purge:cache`.
- **Options** : `--status=active|inactive|all`, `--path=plugins/<slug>`, `--scope=all|cdn|page|object`.
- **Ségrégation anti-faux-positifs grep** : `snippets/{active,inactive}/`, `flowmattic/workflows/{active,inactive}/`, `elementor/{pages,templates}/{published,draft}/`.
