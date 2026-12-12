# Catalogue REST API & 7 Playbooks MECE — WP Agent Bridge

> Référence technique rattachée à [`AGENTS.md`](../../AGENTS.md). Base REST : `/wp-json/agent-bridge/v1/`. Pour les paramètres exacts, valeurs par défaut et `key_signals` en temps réel sur un site donné, interroger `GET /capabilities` (JSON).

---

## 1. Catalogue Complet des Endpoints REST (`agent-bridge/v1/`)

| Endpoint | Méthode | Rôle |
| :--- | :---: | :--- |
| `/ping` | GET | Test de connectivité, horodatage serveur, nom du site. |
| `/capabilities` | GET | Schéma dynamique, permissions actives, playbooks procéduraux et générateur `SKILL.md` compact (`?format=skill\|markdown`, `?description=`). |
| `/system` | GET | Versions WP/WC/PHP/MySQL, constantes runtime (`SAVEQUERIES`, `SCRIPT_DEBUG`, révisions, mémoire), plugins (`?plugins=active\|inactive\|all`, défaut `active`), HPOS, Action Scheduler. |
| `/system/database` | GET | Taille BDD, top 15 tables, empreinte autoload `wp_options` (seuil 800 Ko + options orphelines), transients, cache objet. |
| `/system/mail` | GET | Diagnostic SMTP & transactionnel (FluentSMTP, WP Mail SMTP, Post SMTP, MailPoet/MSS), secrets caviardés, alerte `mail()`, échecs récents. |
| `/system/mail/subscriber` | GET | Statut abonné MailPoet (`?email=`), segments et alerte bounce critique. |
| `/system/security` | GET | Durcissement (`DISALLOW_FILE_EDIT/MODS`, `SAVEQUERIES`, `SCRIPT_DEBUG`, `WP_DEBUG_DISPLAY`, XML-RPC, SSL, préfixe BDD, plugins sécurité/cache). |
| `/system/search` | GET | Recherche globale lecture seule dans `wp_posts`, `wp_options` (hors transients, secrets caviardés) et snippets (`?q=`, `?scope=all\|posts\|options\|snippets`, `?limit=20`). |
| `/theme/options` | GET | Options décodées Woodmart (`xts-woodmart-options`), Elessi (`elessi_options`), Customizer CSS, JS custom et theme mods (`?target=all\|woodmart\|elessi\|customizer\|mods`). |
| `/theme/overrides` | GET | Surcharges de templates WooCommerce du thème actif avec comparaison de versions. |
| `/theme/child` | GET | Code et en-têtes `functions.php` et `style.css` du thème enfant (sans streamer le parent si absent). |
| `/theme/custom-css` | GET | CSS personnalisé agrégé (Customizer, blocs responsives Woodmart `global/desktop/tablet/mobile`, `style.css` enfant). |
| `/code/plugins` | GET | Arborescence des plugins et `mu-plugins/` (`?status=active\|inactive\|all`, défaut `active`). |
| `/code/file` | GET | Lecture sandboxée (`realpath()`) d'un fichier PHP/JS/CSS. |
| `/code/checksums` | GET | Empreintes MD5/SHA256, mtime et tailles pour diff local/prod (`?path=plugins/...`, `?algo=md5\|sha256`). |
| `/code/zip` | GET | Export ZIP à la volée d'un plugin ou thème enfant sans `.git`/logs/secrets (`?path=`, `?format=stream\|base64`). |
| `/elementor/export-all` | GET | Export groupé en 1 appel de toutes les pages, templates, kit et formulaires (`?status=`). |
| `/elementor/list` | GET | Liste des pages/posts/templates Elementor (`elementor_library`, `?status=`). |
| `/elementor/item/{id}` | GET | Arbre JSON `_elementor_data` décodé et réglages de page. |
| `/elementor/forms` | GET | Inventaire des formulaires Elementor (champs, actions, webhooks). |
| `/elementor/kit` | GET | Couleurs globales, polices et design tokens du Kit Elementor actif. |
| `/snippets` & `/snippets/{id}` | GET | Liste et code complet unifiés WPCode + Code Snippets (`?status=active\|inactive\|all`, `?source=`, `?type=`) avec `admin_edit_url` direct. Aliases legacy : `/wpcode/snippets`, `/wpcode/snippet/{id}`. |
| `/logs/sources` | GET | Fichiers journaux disponibles (`debug.log`, `wc-logs/*.log`, logs custom) avec tailles et dates. |
| `/logs/view` & `/logs/custom` | GET | Extraction `fseek` mémoire-sûre des $N$ dernières lignes avec filtrage d'erreurs et sandbox `wp-content/`. |
| `/logs/errors-summary` | GET | Crash Watch : erreurs fatales PHP, exceptions et erreurs passerelles (Stripe, Alma, PayPal) dédoublonnées avec attribution composant (`?limit=15`, `?include_payments=true`, `?days=2`). |
| `/logs/emails` | GET | Journaux d'envoi d'e-mails BDD (WP Mail Logging, FluentSMTP, Post SMTP, WP Mail SMTP) avec PII caviardée. |
| `/logs/payment-logs` | GET | Alias vers `/woocommerce/payment-logs` accessible via module `logs` ou `woocommerce`. |
| `/crons` | GET | Tâches WP-Cron, prochaines exécutions, récurrences, tâches en retard et arguments. |
| `/action-scheduler` | GET | File Action Scheduler (in-progress, failed, pending), rétention, alerte bloat et logs d'erreurs. |
| `/flowmattic/export-all`, `/workflows`, `/workflow/{id}` | GET | Export groupé, liste avec stats et détail JSON natif (`?format=export`) des workflows FlowMattic. |
| `/analytics/overview`, `/summary`, `/pages`, `/referrers`, `/campaigns`, `/devices`, `/geo`, `/conversions` | GET | Intelligence trafic & conversion Independent Analytics (360°, pages, UTM, appareils, géo, conversions). |
| `/meta/fields`, `/meta/acf`, `/meta/post/{id}` | GET | Catalogue des champs custom (`register_post_meta` + ACF récursif + Options Pages) et métadonnées catégorisées d'un objet. |
| `/woocommerce/summary` | GET | Santé boutique, volumes produits, hygiène commandes fantômes (HPOS `wc_orders` + `wc_order_operational_data`), passerelles, zones livraison, options cache produit. |
| `/woocommerce/payment-logs` | GET | Logs ciblés Stripe/Alma/PayPal avec résolution sans hash, filtre date (`since`/`until`), `count_only=true`, `order_id`, streaming inverse et caviardage. |
| `/woocommerce/products` & `/product/{id}` | GET | Catalogue paginé avec `image_id`, `image_url`, `gallery_image_ids`, filtres postmeta (`exclude_meta_key`, `meta_key/value/compare`) et fiche produit détaillée + SEO unifié. |
| `/woocommerce/coupons` & `/coupon/{id}` | GET | Liste filtrable et diagnostic profond d'un code promo (`is_valid_now`, `usage_left`, `_coupon_held_keys`, 10 dernières commandes). |
| `/woocommerce/orders` & `/order/{id}` | GET | Commandes anonymisées RGPD avec drapeau `is_paid`, lignes articles, coupons, expédition (`fs_costs`), notes passerelles et métas nettoyées. |
| `/woocommerce/settings` & `/shipping` | GET | Config boutique, politiques de rétention RGPD, zones/méthodes de livraison et matrices Flexible Shipping / Table Rate. |
| `/woocommerce/analytics/sales`, `/pacing`, `/top-performers`, `/stock` | GET | KPIs ventes natifs (`wc_get_is_paid_statuses()`), saisonnalité/pacing Ads (décades, fenêtres paie, dayparting 24h), best-sellers (`exclude_meta_key`, visuels) et valorisation/stock dormant. |
| `/woocommerce/webhooks`, `/emails`, `/account-tabs` | GET | Webhooks (échecs `>= 5`), e-mails transactionnels & statuts silencieux, onglets Mon Compte (Reflection + Woodmart/Elementor). |
| `/content/pages`, `/page/{id}`, `/posts`, `/post/{id}`, `/custom-post-types` | GET | Pages, articles, CPT (statuts, blocs Gutenberg, shortcodes, hiérarchie, SEO normalisé). |
| `/content/seo-audit`, `/seo/settings`, `/redirections`, `/redirections/404` | GET | Audit SEO global multi-plugins (Rank Math, Yoast, TSF, SEOPress, AIOSEO), réglages globaux, règles 301/302/410 et logs 404 regroupés par `pattern_clusters`. |
| `/performance/templates-urls`, `/profile`, `/autoload`, `/plugins-summary`, `/caching` (alias `/system/caching`) | GET | Découverte 5 archétypes e-commerce, profilage TTFB/SQL/RAM/CWV natifs par URL, bloat autoload, empreinte BDD par plugin, diagnostic cache multi-couches & constantes `wp-config.php`. |
| `/performance/cache/purge` (alias `/system/cache/purge`) | POST | Purge non destructive des caches volatiles (`?scope=all\|cdn\|page\|object`). |
| `/pmpro/levels`, `/members`, `/member/{user_id}` | GET | Audit Paid Memberships Pro (niveaux, anomalies de durée, abonnements, commandes caviardées). |
| `/masterstudy/courses`, `/user/{user_id}/courses` | GET | Audit MasterStudy LMS (cours, liaison WooCommerce/PMPro, progression et expirations). |
| `/tracking/audit`, `/orders`, `/logs` | GET | Audit 360° Meta CAPI + Google Ads Server-Side, cohérence CMP/`woo_gads_consent`, commandes et logs unifiés. |
| `/guardian/snapshot` | GET | Snapshot sentinelle nocturne en 1 appel (`?since=`, `?top=`, `?review_since=`) : chiffres bruts datés sans verdict, cache transient 60 s, isolation `try/catch` par section (`meta`, `php`, `payments`, `orders`, `alma`, `stock`, `scheduler`, `mail`, `feeds`, `whatsapp`, `reviews`, `changes`). |

---

## 2. Les 7 Playbooks Procéduraux MECE (`includes/class-playbooks.php`)

Pour éviter toute dilution d'attention LLM et toute collision de routage, chaque endpoint appartient à l'un des **7 piliers maîtres MECE** (adaptés dynamiquement aux permissions actives) :

1. **`seo_content_audit`** — SEO, hiérarchie de contenus, redirections 301/404 et visibilité (`/content/seo-audit` → `/content/seo/settings` → `/content/pages` → `/content/page/{id}` → `/content/redirections` → `/content/redirections/404` → `/content/custom-post-types`).
2. **`agency_performance_audit`** — Performance multi-templates, cache & Core Web Vitals (`/performance/caching` → `/performance/templates-urls` → `/performance/profile` → `/performance/plugins-summary` → `POST /performance/cache/purge`).
3. **`database_system_hygiene`** — Santé système, bloat BDD, crons & sentinelle (`/system` → `/system/database` → `/woocommerce/summary` → `/action-scheduler` → `/crons` → `/logs/errors-summary` → `/system/search` → `/guardian/snapshot`).
4. **`order_checkout_troubleshoot`** — Dépannage commandes, passerelles, e-mails, tracking & LMS/PMPro (`/woocommerce/orders` → `/woocommerce/order/{id}` → `/woocommerce/payment-logs` → `/snippets` → `/system/mail` → `/woocommerce/emails` → `/logs/emails` → `/system/mail/subscriber` → `/woocommerce/webhooks` → `/tracking/orders` → `/pmpro/member/{user_id}` → `/masterstudy/user/{user_id}/courses`).
5. **`ecommerce_bi_analytics`** — Ventes natives, pacing Ads, stock, trafic & tracking (`/woocommerce/analytics/sales` → `/woocommerce/analytics/top-performers` → `/woocommerce/analytics/stock` → `/analytics/overview` → `/analytics/campaigns` → `/tracking/audit` → `/woocommerce/analytics/pacing`).
6. **`shipping_logistics_audit`** — Zones de livraison, méthodes et matrices Flexible Shipping (`/woocommerce/shipping` → `/woocommerce/settings` → `/woocommerce/order/{id}`).
7. **`code_theme_integrations`** — Architecture code, surcharges WC, thème, checksums, snippets & automations (`/theme/overrides` → `/theme/child` → `/theme/custom-css` → `/code/checksums` → `/flowmattic/workflows` → `/elementor/forms` → `/snippets` → `/meta/fields` → `/woocommerce/account-tabs` → `/system/search`).
