# Kadens

Webapp de **planification** d'entraînements sportifs (muscu, course/trail, vélo, natation, mobilité). Pas de tracking cardio — Strava couvre déjà ce besoin ; le réalisé de la muscu, lui, se logue série par série. L'objectif est l'amont : bâtir une bibliothèque d'exercices, composer des séances, construire des plans multi-semaines réutilisables, les poser sur un calendrier, et comparer prévu vs réalisé.

Les décisions d'architecture et les règles du projet vivent dans [`CLAUDE.md`](./CLAUDE.md), le détail par fonctionnalité dans [`docs/`](./docs) — ce README ne fait qu'orienter.

## Stack

- **Symfony 8.1** (full-stack, rendu serveur), PHP 8.4
- **Twig** + **Stimulus** + **Turbo** — pas de SPA, pas de framework front lourd
- **AssetMapper** pour les assets (pas de Webpack Encore)
- **Doctrine ORM** + **MariaDB 10.4** (même version en dev et en prod pour éviter tout écart)
- **Docker** pour l'environnement de dev uniquement — la prod mutualisée ne fait pas tourner de conteneurs
- Déploiement CI/CD (GitHub Actions) vers un hébergement mutualisé Infomaniak

## État du projet

Toutes les phases prévues sont livrées, y compris le suivi de séance en direct (app Android, dépôt `kadens-mobile`).

## Prérequis

- PHP 8.4 avec les extensions `ctype`, `iconv`, `pdo_mysql`
- [Composer](https://getcomposer.org/)
- Docker et Docker Compose (pour la base de données)
- Le [Symfony CLI](https://symfony.com/download) (recommandé)

## Installation

```bash
composer install
docker compose up -d
symfony console doctrine:migrations:migrate
```

Copier `.env` en `.env.local` si des valeurs locales doivent surcharger les valeurs par défaut (`DATABASE_URL` notamment).

## Lancer le projet

```bash
symfony server:start
```

Ou avec le serveur PHP intégré :

```bash
php -S 127.0.0.1:8000 -t public
```

Un service Mailpit est disponible en dev (`compose.override.yaml`) pour intercepter les mails envoyés par l'application, accessible sur le port `8025`.

## Tests

```bash
vendor/bin/phpunit
```

La base de test (`<db>_test`) n'a pas besoin des migrations : au lancement,
`tests/bootstrap.php` compare son schéma aux entités et la reconstruit s'il
diffère.

## Analyse statique

PHPStan au niveau 8, avec les extensions Symfony, Doctrine et PHPUnit
(configuration : [`phpstan.dist.neon`](./phpstan.dist.neon)). Il lit le
conteneur compilé de l'env `dev` : le régénérer après un changement de services.

```bash
php bin/console cache:warmup --env=dev
composer phpstan
```

## Déploiement

Le déploiement est automatisé via [`.github/workflows/deploy.yml`](./.github/workflows/deploy.yml) : sur une PR vers `main`, le build, les tests et PHPStan tournent sans rien déployer ; à chaque push sur `main`, ils tournent de nouveau, puis un déploiement vers l'hébergement mutualisé Infomaniak attend une validation manuelle dans l'onglet Actions avant d'être exécuté (rsync + migrations + cache warmup côté serveur).
