# Audit de sécurité — R.MANA Chèques Cadeaux (v1.0 → v1.1)

Plugin WordPress/WooCommerce générant des images de chèques cadeaux personnalisées.

## Verdict
Aucune faille critique (pas de SQLi, XSS, ni RCE). Bonnes pratiques déjà en place
(validation par clé de commande, re-troncature serveur, `esc_url`, API WooCommerce).
Correctifs de durcissement appliqués ci-dessous.

## Correctifs appliqués (v1.1)

| # | Sévérité | Problème | Correctif |
|---|----------|----------|-----------|
| 1 | 🟠 Moyenne | Images stockées dans `wp-content/uploads/` (dossier public) : la route « sécurisée » par clé de commande était contournable par accès direct à l'URL, la protection reposant uniquement sur le token du nom de fichier. | Ajout automatique de `.htaccess` (Apache 2.2/2.4) et `web.config` (IIS) interdisant l'accès direct, en plus de l'`index.php`. Appliqué aussi aux installations existantes (idempotent). Les fichiers restent lus côté serveur → aucun impact fonctionnel. |
| 2 | 🟡 Faible | Aucune expiration : le dossier grossit indéfiniment. | Tâche cron quotidienne purgeant les images de plus de 12 mois (rétention > validité de 6 mois → aucun chèque valide supprimé). Ajustable via le filtre `rmana_retention_jours`. |
| 3 | 🟡 Faible | Paramètre `template` concaténé sans validation (path traversal, non atteignable actuellement). | `basename()` sur le template et sur les noms de fichiers avant construction des chemins. |
| 4 | 🔵 Mineure | Téléchargement sans en-tête `nosniff`. | Ajout de `X-Content-Type-Options: nosniff`. |

## Points connus non modifiés (comportement natif WooCommerce)
- L'accès au téléchargement repose sur la clé de commande (`order_key`), sans expiration.
  C'est le modèle standard WooCommerce pour les téléchargements invités.

## Compatibilité
`php -l` : aucune erreur de syntaxe. Aucun changement du comportement nominal
(génération, téléchargement, email, verrouillage quantité) — uniquement du durcissement.
