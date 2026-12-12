# ROADMAP — WP Agent Bridge (`woo-get-data-for-ai`)

> Feuille de route technique et produit de l'extension publique `SOYOO974/woo-get-data-for-ai` (version actuelle : `v1.46.0`).
> **4 piliers inébranlables** : 100 % lecture seule (`GET` + `POST /performance/cache/purge`), caviardage RGPD/secrets temps réel, streaming mémoire `fseek` + anti-brute-force, et sobriété absolue (zéro « usine à gaz »).

---

## 1. Prochaines Releases & Corrections

### Récemment livré (v1.42.0 → v1.46.0)
- [x] **v1.46.0** — Sections `whatsapp` et `reviews` + paramètre `review_since` dans `GET /guardian/snapshot` et durcissement PII E.164.
- [x] **v1.45.5** — Générateur `SKILL.md` compact en pyramide inversée (`<= 14 Ko`, `<= 250` lignes, YAML `description: >-` robuste).
- [x] **v1.45.0–v1.45.4** — Sonde `soyoo_is_guardian_probe()`, statuts payés dynamiques `wc_get_is_paid_statuses()`, correctif SQL HPOS `wc_order_operational_data` et cohérence `woo_gads_consent`.
- [x] **v1.44.0** — Snapshot nocturne `GET /guardian/snapshot` en 1 appel + `Change_Journal` passif + compilation i18n `.l10n.php`.

### Priorités produit & diagnostics techniques (Court terme)
- [ ] **Indicateur d'environnement (`WP_ENVIRONMENT_TYPE`)** — Exposition dans `/ping` et `/system` + badge visuel admin (Production / Staging / Local) pour adapter la prudence des agents IA.
- [ ] **Audit SEO & Contenu approfondi** — Images sans balise `alt` (`/content/seo-audit?include_images=true`), vérification `sitemap.xml` / `robots.txt` (`/content/sitemap-status`) et contrôle de la hiérarchie sémantique `<h1>`–`<h6>` dans `/content/page/{id}` & `/post/{id}`.
- [ ] **Cartographie des assets CSS/JS & dépréciations PHP 8.2/8.3** — Inspection `$wp_scripts`/`$wp_styles` (scripts bloquants dans `<head>`, trackers tiers) via `GET /system/assets` et détection `E_DEPRECATED` dans `debug.log` via `GET /system/deprecations`.
- [ ] **Funnel panier & callbacks API WooCommerce** — Ratio sessions actives / commandes (`GET /woocommerce/analytics/cart-funnel`) et requêtes `?wc-api=*` en erreur (`GET /woocommerce/api-logs`).
- [ ] **Contrôleur Formulaires d'agence (`GET /forms`)** — Support lecture seule de Gravity Forms, Fluent Forms et WPForms (champs, notifications, webhooks CRM) en complément d'Elementor Forms.

---

## 2. Backlog & Idées Produit

### Écosystème IA & Connectivité
- [ ] **Serveur MCP natif (`@wp-agent-bridge/mcp`)** — Package npm léger exécutable via `npx` exposant les outils prêts à l'emploi (`wp_health_check`, `wp_get_recent_errors`, `wp_get_theme_overrides`, `wp_get_order_diagnosis`).
- [ ] **Export Packs de démarrage IA** — Téléchargement 1-clic `.cursorrules`, `.windsurfrules` et fiche projet Claude/Antigravity.
- [ ] **Rapports de pré-audit Marque Blanche (Markdown / HTML PDF A4)** — Compilation automatisée de `/system/database`, `/system/security`, `/system/mail`, `/content/seo-audit` et `/woocommerce/analytics/sales`.

### Gouvernance Agence & Monétisation (LTD)
- [ ] **Gestion multi-développeurs & jetons scopés** — Jetons multiples nommés, dates d'expiration temporaires (7/14/30 j), scopes par module, révocation granulaire et traçabilité par jeton dans les logs.
- [ ] **Marque Blanche & Stealth Mode** — Personnalisation identité plugin, masquage menu non super-admin (`WP_AGENT_BRIDGE_STEALTH`), verrouillage anti-désactivation et nettoyage des liens externes.
- [ ] **Infrastructure de licences (LTD)** — Clés de licence (Lemon Squeezy / Freemius / License Manager), validation API, quotas par palier (Freelance 5 sites / Studio 25 sites / Agency Pro illimité), révocation à distance et flux PUC protégé.

### Page Builders & Fleet Management
- [ ] **Support Bricks Builder & Divi** — Inspection lecture seule des templates, conditions d'affichage et layouts.
- [ ] **CLI Fleet Profile (`sites.json`) & compatibilité MainWP / WP Umbrella** — Synchronisation multi-sites en 1 commande et distribution centralisée de la configuration.
