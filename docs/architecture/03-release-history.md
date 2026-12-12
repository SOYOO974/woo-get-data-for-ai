# Historique Technique des Releases — WP Agent Bridge

> Référence rattachée à [`AGENTS.md`](../../AGENTS.md). Synthétise les évolutions structurantes et garde-fous anti-régression récents (`v1.42.0` → `v1.46.0`). Pour l'historique complet antérieur (`v1.0.1` → `v1.41.0`), consulter les tags Git et les **GitHub Releases** de `SOYOO974/woo-get-data-for-ai`.

---

## v1.46.0 (2026-11-26)
- **`GET /guardian/snapshot`** :
  - Ajout du paramètre optionnel `review_since` (`YYYY-MM-DD` ou ISO 8601, borné à 30 j, inclus dans la clé transient 60 s).
  - Nouvelle section lecture seule `whatsapp` (détection Cloud API/ManyChat, détection de connecteurs bannis `wawp`/`ultramsg` dans plugins et snippets actifs, compteurs 7 j `sent_7d`, `trial_wa_id_skipped_7d`, `failed_7d`, `triggers_7d`, `last_error` nettoyé <= 160 car.).
  - Nouvelle section lecture seule `reviews` (découverte dynamique `*_review_email_logs`, compteurs 30 j `reviews_created_30d`, `reminders_sent_30d`, email/WhatsApp).
  - Durcissement `Change_Journal::scrub()` contre les numéros E.164 sans `+` et préfixes `00`.

## v1.45.5 (2026-11-25)
- **Générateur `SKILL.md` compact en pyramide inversée (`<= 14 Ko`, `<= 250` lignes)** : refactorisation de `Playbooks::generate_skill_markdown()` (YAML `description: >-` <= 300 car., quickstart cURL en tête, tableaux des 7 playbooks et routes actives, renvoi vers `GET /capabilities` JSON pour les schémas détaillés). Ajout du module `tracking` dans `get_capabilities_catalog()` et détection `/guardian`.

## v1.45.4 (2026-11-24)
- **Cohérence consentement `Tracking_Controller`** : suppression du faux positif `tracking_cookie_name_mismatch` quand la bannière native `woo_gads_consent` cohabite avec `woo-fb-tracking-server-side >= 2.2.0` (qui lit nativement `woo_gads_consent` en Priorité 1). Détection élargie des dossiers plugins via constantes `WOO_GADS_PLUGIN_DIR` / `WFBT_PLUGIN_BASENAME`.

## v1.45.3 (2026-11-20)
- **Correctif SQL HPOS `GET /woocommerce/summary`** : jointure `LEFT JOIN {$wpdb->prefix}wc_order_operational_data` pour `date_paid_gmt` (absent de `wc_orders`) + filtre `o.type = 'shop_order'` exploitant l'index composite HPOS `type_status_date`.

## v1.45.2 (2026-11-17)
- **Statuts payés dynamiques `wc_get_is_paid_statuses()`** : intégration dans `Woocommerce_Controller` (`sales`, `top-performers`, `pacing`) et `Guardian_Controller` (`orders`, `alma`, `stock`), exposition du booléen `is_paid` et de `orders.missing_paid_statuses`.

## v1.45.1 (2026-11-03)
- **Audit Google Ads (`Tracking_Controller`)** : support des colonnes `status`/`message` (`woo-gads-tracking-server-side >= v1.5.5`) avec rétrocompatibilité `< v1.5.5`, lecture multi-alias des Click IDs (`_woo_gads_gclid`, `_gads_gclid`, `_gclid`) et séparation `ignored_count` vs erreurs API.

## v1.45.0 (2026-10-28)
- **Sonde Guardian** : ajout de `meta.urls` (`cart`, `checkout`, `shop` localisés) dans `/guardian/snapshot` et du helper global `soyoo_is_guardian_probe()` (détection User-Agent `SOYOO-Guardian-Probe` à usage strictement suppressif côté tracking).

## v1.44.0 (2026-10-28)
- **Nouveau module `guardian` (`GET /guardian/snapshot`) & `Change_Journal`** : snapshot nocturne 1-appel sans verdict, cache 60 s, isolation `try/catch` par section, journal passif `wp_agent_bridge_change_journal` (FIFO 300) et `wp_agent_bridge_mail_failures` (100), intégration en étape 8 du Pilier 3 `database_system_hygiene`. Génération de `woo-get-data-for-ai-fr_FR.l10n.php` par `cli/sync-i18n.php`.

## v1.43.1 → v1.43.5 (2026-10-12 → 2026-10-23)
- **v1.43.5** : YAML `description: >-` robuste, préservation des descriptions personnalisées et encodage UTF-8 sans BOM LF.
- **v1.43.4** : Exclusion des traces informatives `WP_Automatic_Updater` dans Crash Watch (`/logs/errors-summary`).
- **v1.43.3** : Correctif PHP 8+ `ArgumentCountError` sur `sanitize_callback => 'floatval'` dans `/woocommerce/analytics/pacing`.
- **v1.43.2** : Normalisation des clés manglées (`\0`), projection `\stdClass` et support `\UnitEnum` dans `Redaction::redact_data()`.
- **v1.43.1** : Détection déterministe des cycles d'objets (`spl_object_id`) et plafond de récursion (`depth >= 20`) dans `Redaction::redact_data()`.

## v1.42.0 → v1.43.0 (2026-09-25 → 2026-10-09)
- **v1.43.0** : Exposition `image_id`/`image_url`/`gallery_image_ids` et filtres postmeta (`exclude_meta_key`, `meta_key/value/compare`) sur `/woocommerce/products` et `/top-performers`.
- **v1.42.1** : Correctif import namespace `use WPAgentBridge\Payment_Logs;`.
- **v1.42.0** : Détection auto des mises à jour PUC en admin (cooldown 60 s + bouton 1-clic) et agrégation automatique des erreurs passerelles de paiement dans Crash Watch.
