# lnkx.fr — site vitrine (copie de l'état en ligne)

Copie du contenu de `/lnkx.fr` (racine web du compte o2switch) au 04/12/2026 : site statique Astro **déjà compilé**
(HTML, `_astro/`, sitemaps, robots) plus deux fichiers d'infrastructure :

- `.htaccess` : redirections HTTPS/apex, accès direct à `r.php` interdit, réécriture des liens courts `/[a-z0-9]{6}`.
- `r.php` : passerelle vers le front controller Symfony de `api.lnkx.fr` (liens courts). **Ne pas redéployer à la légère.**

Les fichiers `*.txt` à nom hexadécimal à la racine sont des fichiers de vérification publics (type clé IndexNow).
Les dossiers vides `cgi-bin/` et `.well-known/acme-challenge/` existent sur le serveur mais ne sont pas suivis par git.

## Règles
- Aucun secret dans ce dépôt (mots de passe, clés API, `.env`, sauvegardes zip/sql sont ignorés).
- La source Astro d'origine n'est pas ici : les modifications SEO sont faites directement dans le HTML compilé.
- Déploiement : `deploy-build.sh` produit un zip des seuls fichiers modifiés (jamais `.htaccess` ni `r.php`),
  à envoyer par le Gestionnaire de fichiers cPanel dans `/lnkx.fr`.
