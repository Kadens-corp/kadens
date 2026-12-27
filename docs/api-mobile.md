# API mobile de Kadens

Le contrat entre le serveur Symfony et l'app Android « Kadens Live » (KL-21 et
suivants). « Kadens Plan » y prend la connexion (§6.1) et `GET /api/planning`
(§6.14). Un seul mécanisme d'authentification, un seul format d'erreur.

Ce document est la **référence d'implémentation du client**. Le *pourquoi* de
chaque décision vit ailleurs et n'est pas recopié ici : les règles verrouillées
sont dans [`CLAUDE.md`](../CLAUDE.md) §3, qui renvoie au document de chaque
fonctionnalité.

Tous les exemples `curl` de ce fichier ont été **réellement exécutés** contre le
serveur de développement (`https://127.0.0.1:8000`, compte
`demo-api@kadens.test`) le 2 août 2026 — le 5 août pour §6.10, ajouté par KL-43 —
et les réponses sont collées telles quelles — seules les clés secrètes sont raccourcies. Le `-k` des exemples
n'existe que pour le certificat auto-signé du serveur local : en production, il
n'a rien à faire là.

---

## 1. Le socle

### URL de base

Le client ne code jamais l'URL en dur : il la reçoit dans le QR d'appairage
(§3) et la valide par `GET /api/ping`. En production,
`https://kadens.antoninpamart.fr`.

### Format

- Requêtes et réponses en **JSON**, `Content-Type: application/json` sur tout
  corps envoyé.
- Réponses de succès en UTF-8 non échappé (`JSON_UNESCAPED_UNICODE`) : les noms
  d'exercices français partent en clair, pas en `\uXXXX`. Les réponses d'erreur,
  elles, échappent — sans conséquence, un décodeur JSON rend la même chaîne.
- **Unités normalisées** : charges en **kg** (décimal), distances en **mètres**,
  durées en **secondes**. Jamais de texte mixte type « 5 km ». Le seul champ
  pré-formaté est `summary` (§6.5).
- Dates seules en `AAAA-MM-JJ`, horodatages en **ISO 8601** — voir la limite
  connue du §7 sur les fuseaux.

### Authentification

Un **jeton porteur** dans l'en-tête `Authorization`, et rien d'autre :

```
Authorization: Bearer 9873ffbd6e6138c252ba375ae54c72052341d72977c86d35d9f914acdc036dca
```

- 64 caractères hexadécimaux (256 bits d'aléa). Le serveur n'en stocke que
  l'empreinte SHA-256 : **il est rendu une seule fois**, par la réponse qui
  l'émet. Perdu, il se remplace, il ne se retrouve pas.
- **Expiration glissante de 90 jours** : chaque requête authentifiée repousse
  l'échéance. Un téléphone dont on se sert ne se déconnecte jamais.
- Le pare-feu `^/api` est **stateless** : aucune réponse ne pose de cookie, il
  n'y a ni session ni CSRF à gérer côté client.

**Contrat à respecter : ne jamais envoyer d'en-tête `Authorization` sur
`POST /api/auth/login`, `POST /api/auth/pair` ni `GET /api/app-version`.**
L'authenticator se déclenche sur la seule présence d'un `Bearer`, quelle que soit
la route : un jeton périmé présenté là ferait échouer la requête **avant** le
contrôleur, et la reconnexion serait impossible. Le flux de reconnexion est donc :

```
401 → effacer le jeton local → POST /api/auth/login (sans en-tête)
```

`POST /api/auth/logout`, lui, **exige** l'en-tête : c'est le jeton présenté qu'il
révoque.

### Erreurs

Toutes les erreurs suivent la **RFC 9457**, en `application/problem+json` :

```json
{ "type": "about:blank", "title": "Unauthorized", "status": 401, "detail": "Authentification requise." }
```

| Champ | Rôle |
|---|---|
| `type` | Toujours `about:blank`. Il n'y a pas de catalogue de types à connaître. |
| `title` | Le libellé HTTP du statut, en anglais. Dérivé du code, jamais écrit à la main. |
| `status` | Le code HTTP, répété dans le corps. |
| `detail` | Un message en français, destiné à être lu. **Ne jamais l'analyser** : il change sans préavis, c'est `status` qui décide du comportement. |
| `violations` | *(422 uniquement)* La liste `{field, message}` des champs refusés. |

Aucun détail interne ne sort jamais : ni trace de pile, ni requête SQL, ni nom de
classe, y compris sur une 500. Un 409 dit qu'il y a conflit, pas quelle ligne le
provoque.

**Statuts communs à tous les endpoints**

| Code | Quand |
|---|---|
| `401` | Jeton absent, inconnu, révoqué ou périmé. Les quatre cas rendent la **même** réponse, à dessein. En-tête `WWW-Authenticate: Bearer`. |
| `403` | Authentifié, mais la ressource est à quelqu'un d'autre. |
| `404` | Ressource introuvable — ou invisible, sur les endpoints où distinguer serait un oracle (§6.6). |
| `405` | Mauvaise méthode. En-tête `Allow` avec les méthodes acceptées. |
| `429` | Limiteur de débit. En-tête `Retry-After` en **secondes**, à respecter. |
| `500` | Défaut serveur. Rejouable tel quel : rien n'a été écrit à moitié (§4.4). |

---

## 2. Table des endpoints

| # | Méthode | Chemin | Jeton | Ticket |
|---|---|---|---|---|
| 6.1 | `POST` | `/api/auth/login` | non | KL-11 |
| 6.2 | `POST` | `/api/auth/pair` | non | KL-46 |
| 6.3 | `POST` | `/api/auth/logout` | oui | KL-11 |
| 6.4 | `GET` | `/api/me` | oui | KL-11 |
| 6.4 | `GET` | `/api/ping` | oui | KL-10 |
| 6.5 | `GET` | `/api/bootstrap` | oui | KL-14 |
| 6.6 | `GET` | `/api/exercises/{id}/history` | oui | KL-17 |
| 6.11 | `PUT` | `/api/exercises/{id}/setup` | oui | #8 mobile |
| 6.7 | `GET` | `/api/schedule/{uuid}` | oui | KL-15 |
| 6.8 | `PUT` | `/api/schedule/{uuid}` | oui | KL-16 |
| 6.9 | `DELETE` | `/api/schedule/{uuid}` | oui | KL-16 |
| 6.10 | `GET` | `/api/app-version` | **non** | KL-43 |
| 6.12 | `PUT` | `/api/messages/{id}/seen` | oui | messages programmés |
| 6.13 | `GET` | `/api/badges` | oui | #145 |
| 6.14 | `GET` | `/api/planning` | oui | Kadens Plan |
| 6.14 | `POST` | `/api/calendar/feed` | oui | Kadens Plan |
| 6.15 | `GET` `PUT` `DELETE` | `/api/plans/{uuid}` | oui | Kadens Plan |
| 6.15 | `POST` `DELETE` | `/api/plans/{uuid}/calendar` | oui | Kadens Plan |
| 6.15 | `POST` `DELETE` | `/api/plans/{uuid}/share` | oui | Kadens Plan |
| 6.15 | `POST` | `/api/plans/{uuid}/give` | oui | Kadens Plan |
| 6.15 | `GET` | `/api/plans/{uuid}/export` | oui | Kadens Plan |
| 6.16 | *idem* | `/api/workouts/{uuid}` et ses sous-chemins | oui | Kadens Plan |
| 6.17 | `PUT` | `/api/exercises/{uuid}` | oui | Kadens Plan |
| 6.17 | `PUT` | `/api/exercises/{uuid}/image` | oui | Kadens Plan |

Deux routes **web** complètent le protocole d'appairage — elles vivent hors de
`^/api`, sur la session du navigateur, et le mobile ne les appelle jamais :
`POST /pairing/code` et `GET /pairing/{id}/status` (§3).

---

## 3. Protocole d'appairage

Le chemin nominal pour connecter un téléphone. La saisie du mot de passe (§6.1)
n'est que le repli quand la caméra refuse.

### 3.1 Ce que le QR contient

**Le QR ne porte jamais de jeton.** Il porte un code de 8 caractères, à usage
unique, valable **2 minutes** — une photo de l'écran ne vaut donc rien deux
minutes plus tard. Le code est stocké haché côté serveur ; ce qui protège, ce
n'est pas son entropie (8 caractères sur 32 symboles, soit 40 bits) mais la
fenêtre courte, l'usage unique et le limiteur de débit.

Format exact de la charge utile encodée, en JSON compact :

```json
{"url":"https://127.0.0.1:8000","code":"NWJEE6V2","exp":"2026-08-02T22:05:13+00:00"}
```

| Clé | Contenu |
|---|---|
| `url` | **Base** du serveur (schéma + hôte + éventuel sous-répertoire), sans chemin d'endpoint. Le client la garde comme « URL de serveur » et la valide par `GET /api/ping`. C'est ce qui règle l'IP LAN en développement sans rien saisir. |
| `code` | Le code en clair, 8 caractères. Alphabet `23456789ABCDEFGHJKLMNPQRSTUVWXYZ` — ni `O`/`0` ni `I`/`1`/`l`, le code devant rester saisissable à la main en repli. |
| `exp` | Échéance ISO 8601. Passée cette date, `POST /api/auth/pair` refuse. |

Le code est **normalisé avant comparaison** (espaces retirés, mis en
majuscules) : la saisie manuelle `« nwjee6v2 »` retombe donc sur la même
empreinte que le scan.

### 3.2 Le déroulé complet

```
Desktop (session web)                     Téléphone
─────────────────────                     ─────────
POST /pairing/code
  → panneau HTML avec le QR
  → invalide les codes non consommés
    du même compte (« un écran, un code »)
                                          scan du QR → {url, code, exp}
                                          GET  {url}/api/ping      (valide l'URL)
                                          POST {url}/api/auth/pair (échange)
                                                                 → 201 {token, user}
GET /pairing/{id}/status  (sondage)
  → {"used":true,"device":"iPhone 15"}
  → confirmation visuelle, arrêt du sondage
```

Trois règles à connaître côté client :

1. **Le compte vient du code, jamais de la requête.** Le jeton émis est celui de
   l'utilisateur qui a *affiché* le QR. Aucun champ du corps ne peut viser un
   autre compte.
2. **Inconnu, expiré et déjà utilisé rendent le même `400`** — pas 401 : il ne
   faut pas réessayer avec le même code, il faut en demander un autre au
   desktop.
3. **L'usage unique est garanti par la base**, pas par une intention du code :
   deux scans simultanés du même QR ne peuvent pas réussir tous les deux.

### 3.3 Vérification de bout en bout

Émission côté desktop (session web, jeton CSRF `pairing_code`) :

```console
$ curl -sk -b cookies.txt -X POST https://127.0.0.1:8000/pairing/code \
       --data-urlencode "_token=$CSRF"
# → 200, panneau HTML contenant le QR et le code en clair : NWJEE6V2
```

État du code avant l'échange :

```console
$ curl -sk -b cookies.txt https://127.0.0.1:8000/pairing/9/status
{"used":false,"device":null,"expired":false}
```

Échange côté téléphone :

```console
$ curl -sk -X POST https://127.0.0.1:8000/api/auth/pair \
       -H 'Content-Type: application/json' \
       -d '{"code":"NWJEE6V2","deviceName":"iPhone 15 (QR)"}'
{"token":"e5a4371416d4…","user":{"id":4,"email":"demo-api@kadens.test","roles":["ROLE_USER"],"coach":false}}
# HTTP 201
```

Un code déjà consommé, rejoué — ici `KGHM64PT`, échangé quelques minutes plus
tôt dans la même session de vérification :

```console
$ curl -sk -X POST https://127.0.0.1:8000/api/auth/pair \
       -H 'Content-Type: application/json' \
       -d '{"code":"KGHM64PT","deviceName":"Pixel 8 (QR)"}'
{"type":"about:blank","title":"Bad Request","status":400,"detail":"Code d'appairage invalide ou expiré."}
# HTTP 400
```

Et le même, en minuscules et entouré d'espaces, pour montrer que la
normalisation ne rouvre rien — elle ne fait que retomber sur la même empreinte :

```console
$ curl -sk -X POST https://127.0.0.1:8000/api/auth/pair \
       -H 'Content-Type: application/json' \
       -d '{"code":" kghm64pt ","deviceName":"Pixel 8 (QR)"}'
{"type":"about:blank","title":"Bad Request","status":400,"detail":"Code d'appairage invalide ou expiré."}
# HTTP 400
```

Confirmation côté desktop, qui arrête son sondage :

```console
$ curl -sk -b cookies.txt https://127.0.0.1:8000/pairing/9/status
{"used":true,"device":"iPhone 15 (QR)","expired":false}
```

`device` est un **snapshot** du nom d'appareil, pas une relation : révoquer le
jeton plus tard ne l'efface pas. Le sondage s'arrête sur `used`, sur `expired`,
ou sur une réponse non-`ok` (le code a été régénéré ailleurs, donc supprimé).
L'état d'un code qui n'est pas le sien rend **404**, jamais 403 : distinguer
confirmerait son existence.

---

## 4. Protocole de synchronisation

### 4.1 Le partage d'autorité, en une phrase

> **Le téléphone fait autorité sur le réalisé. Le serveur fait autorité sur la
> programmation.**

« Le mobile est la seule source d'écriture du réalisé » ne dit rien du planning.
Déplacer une séance, la renommer, la rattacher à un plan sont des gestes de
**programmation**, ouverts au coach sur le web — un téléphone resté trois jours
hors réseau ramènerait sinon la séance que le coach vient de décaler.

Champ par champ, sur `PUT /api/schedule/{uuid}` :

| Champ | Séance inconnue (création) | Séance connue |
|---|---|---|
| `log` | écrit | **écrase intégralement** |
| `startedAt`, `endedAt` | écrits | **écrasent** |
| `date` | écrite (requise) | **ignorée** |
| `title` | écrit (nomme la séance libre) | **ignoré** |
| `status` | `done` clôture, le reste est sans effet | idem — et rien ne **déclôture** |
| `completionNotes` | écrite si présente | écrite si présente, **jamais effacée** |
| `feeling`, `sessionRpe` | écrits si présents | écrits si présents, **jamais effacés** (axe par axe) |
| `position`, `name` dérivé, tout champ calculé | posés par le serveur | posés par le serveur |

Vérification, sur une séance déjà clôturée — un document qui essaie de tout
changer à la fois :

```console
$ curl -sk -X PUT https://127.0.0.1:8000/api/schedule/019fc483-3f9d-76af-8d5f-f789cddf78d8 \
       -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
       -d '{"date":"2026-12-25","title":"Renommée par le téléphone","status":"planned","log":[]}'
```

```json
{
  "date": "2026-08-02",
  "title": "Haut du corps — force",
  "status": "done",
  "completionNotes": "Dernière série courte, épaule droite sensible.",
  "log": null
}
```

La date, le titre et le statut ont résisté ; la note de clôture est intacte ; le
`log` vide, lui, a bien remplacé le réalisé. C'est exactement le partage
d'autorité.

### 4.2 Idempotence

Deux identifiants sont **posés par le client**, hors réseau, avant que le serveur
sache que quoi que ce soit existe :

- l'`uuid` de la séance datée, dans l'URL du `PUT` ;
- l'`uuid` de chaque série (`log[].sets[].uuid`).

C'est ce qui rend une file de mutations rejouable. Le même document envoyé trois
fois donne **une** séance et **un** jeu de séries ; seul le statut HTTP change :
`201` à la création, `200` ensuite. Cette différence est une information utile —
elle dit au client quelles mutations de sa file étaient déjà passées.

Règle de rédaction du client : **envoyer le document complet**, jamais une série
à la fois. Après l'appel, le réalisé de la séance **est** le document.

### 4.3 Comment les conflits sont tranchés

| Situation | Réponse | Pourquoi |
|---|---|---|
| Le document rejoue un état déjà écrit | `200`, sans changement | Idempotence (§4.2). |
| Le document contredit le planning (`date`, `title`, `status` régressif) | `200`, champs ignorés | Le serveur fait autorité sur la programmation (§4.1). |
| Un `uuid` de série appartient déjà à une **autre** séance | `409` | Le document n'est pas malformé, il entre en conflit avec un état existant. Rien n'est écrit. |
| Un `exerciseId` ou un `sourcePrescribedId` désigne quelque chose d'invisible, d'inconnu, ou la ligne du programme d'une autre séance | `422` + `violations` | Les références se **vérifient avant d'écrire**. Les mettre à `null` laisserait la séance lisible mais muette : plus d'historique, plus de record, plus d'appariement prévu/réalisé, et rien pour le signaler. Inconnu et interdit rendent la même violation. |
| L'`uuid` du corps ne correspond pas à celui de l'URL | `422` | Deux identifiants qui se contredisent dans un upsert, c'est demander au serveur laquelle des deux lignes écrire. |
| La séance existe mais appartient à un autre | `403` | |
| La séance n'existe pas, sur `GET`/`DELETE` | `404` | |

Il n'y a **pas** de fusion automatique, pas de vecteur de version, pas de
résolution à trois voies. Le partage d'autorité est net par champ, ce qui rend
la fusion inutile.

### 4.4 Ce qui n'est jamais écrit à moitié

Le remplacement du réalisé se fait **dans une transaction**. Un `PUT` qui échoue
laisse la séance exactement telle qu'elle était : un `422`, un `409` ou une `500`
sont rejouables tels quels sans nettoyage préalable. Vérifié — après un `409` et
deux `422`, aucune séance fantôme n'apparaît en base.

### 4.5 Le cycle de synchronisation recommandé

```
1. Au démarrage / à la reconnexion :
   GET /api/bootstrap?since=<serverTime du dernier appel réussi>
   → remplacer la bibliothèque par le delta reçu
   → appliquer deleted.exercises / deleted.schedule
   → REMPLACER la fenêtre de séances datées par schedule (voir ci-dessous)
   → stocker serverTime

2. Pendant la séance : tout en local, rien sur le réseau.

3. À la clôture, et à chaque reconnexion, pour chaque séance modifiée :
   PUT /api/schedule/{uuid}   (document complet, rejouable)
   et pour chaque réglage de machine modifié :
   PUT /api/exercises/{id}/setup   (texte complet, rejouable)

4. Écran de progression, en ligne uniquement :
   GET /api/exercises/{id}/history
```

**`window` fait autorité.** La réponse annonce son intervalle en clair et ce
qu'il contient le remplace **en entier** : une séance datée que le client garde
dans cet intervalle et qui n'est pas dans la réponse n'existe plus. Déplacée hors
fenêtre ou supprimée, le geste local est le même — d'où l'absence de pierre
tombale pour un simple déplacement.

**`?since` n'allège que la bibliothèque** (et la liste des disparus). La fenêtre
de séances datées et l'historique partent toujours en entier : la fraîcheur d'une
séance datée n'est portée par aucune colonne (elle dépend de `Workout` → `Block`
→ `PrescribedExercise` → `PrescribedSet`, et aucun niveau n'horodate son parent),
et un delta naïf manquerait en silence le programme que le coach vient de
corriger.

Économie réelle mesurée sur le compte de démonstration : **74 651 octets** pour
un jeu complet, **1 514 octets** pour un delta d'une heure.

---

## 5. Ce qui ne sort jamais de l'API

- **`Workout.notes` et `PlanTemplate.notes`** — le bloc-notes privé du
  propriétaire. Même garde que l'export Excel, le flux ICS et la page publique.
  Un test parcourt tous les endpoints et échoue si la chaîne apparaît quelque
  part. La note d'un **exercice prescrit** (`blocks[].exercises[].notes`) et la
  consigne de la case du plan (`planInstruction`), elles, sortent : elles
  s'adressent à qui exécute.
- **Le calendrier d'autrui.** La bibliothèque d'exercices est symétrique (soi,
  ses coachs, ses athlètes — une séance composée par le coach pose ses variantes
  maison, elles doivent être lisibles), mais `schedule` ne contient **que** les
  séances datées du porteur du jeton.
- **L'historique d'autrui.** `GET /api/exercises/{id}/history` ne lit que le
  réalisé du porteur du jeton, même sur un exercice de la bibliothèque globale
  pratiqué par tout le monde. Un coach y voit *sa* trajectoire, pas celle de son
  athlète ; le réalisé de l'athlète se lit sur `GET /api/schedule/{uuid}`.
- **Le droit d'écrire le réalisé d'autrui.** Le coach lit (`VIEW`), il n'écrit
  pas (`LOG`, propriétaire seul) : un `PUT` de coach sur la séance de son athlète
  rend `403`.

---

## 6. Référence des endpoints

### 6.1 `POST /api/auth/login`

Connexion par mot de passe — **le repli**, quand la caméra refuse. Pas de jeton
en en-tête.

**Corps**

| Champ | Type | Requis | Contrainte |
|---|---|---|---|
| `email` | string | oui | Chaîne non vide. |
| `password` | string | oui | Chaîne non vide. |
| `deviceName` | string | oui | ≤ 100 caractères. Affiché dans `/profile/settings`, où il sert à décider quoi révoquer. |

**Réponse `201`** — le secret n'existe que dans cette réponse.

```console
$ curl -sk -X POST https://127.0.0.1:8000/api/auth/login \
       -H 'Content-Type: application/json' \
       -d '{"email":"demo-api@kadens.test","password":"demo-api-2026","deviceName":"Pixel 8"}'
{"token":"9873ffbd6e6138c252ba375ae54c72052341d72977c86d35d9f914acdc036dca",
 "user":{"id":4,"email":"demo-api@kadens.test","roles":["ROLE_USER"],"coach":false}}
```

`coach` est dérivable de `roles`, mais il est exposé pour que le client n'ait pas
à connaître la convention de nommage de Symfony.

**Erreurs**

| Code | Cas |
|---|---|
| `400` | Champ manquant ou vide, `deviceName` trop long, corps JSON illisible. |
| `401` | Identifiants invalides. **Email inconnu et mot de passe faux rendent le même corps, au caractère près, et en un temps comparable** : la connexion n'est pas un oracle d'existence de compte. Ne rien déduire de la différence. |
| `429` | Plus de **5 tentatives par minute et par IP**. Rendu avant même la lecture du corps : le bon mot de passe ne passe pas davantage. |

```console
$ for i in 1 2 3 4 5 6; do
    curl -sk -o /dev/null -w "%{http_code} " -X POST https://127.0.0.1:8000/api/auth/login \
         -H 'Content-Type: application/json' \
         -d '{"email":"demo-api@kadens.test","password":"mauvais","deviceName":"Pixel 8"}'
  done
401 401 401 401 401 429    # sur la 6e : retry-after: 58
```

### 6.2 `POST /api/auth/pair`

Échange d'un code de QR contre un jeton. Protocole complet au §3.

**Corps**

| Champ | Type | Requis | Contrainte |
|---|---|---|---|
| `code` | string | oui | 8 caractères, normalisé (trim + majuscules). |
| `deviceName` | string | oui | ≤ 100 caractères. |

**Réponse `201`** : identique à celle de `login`.

**Erreurs** : `400` (champ manquant, ou code inconnu / expiré / déjà consommé —
un seul message pour les trois), `429` (**10 par minute et par IP**, rendu avant
toute lecture de la base pour qu'un quota épuisé ne consomme pas non plus un code
valide).

### 6.3 `POST /api/auth/logout`

Révoque **le jeton présenté**, et lui seul. Les autres appareils du compte
restent connectés — « tout révoquer » est un geste explicite de
`/profile/settings`. Révoquer **supprime** la ligne : aucune lecture ultérieure
n'a besoin de se souvenir d'un état « révoqué ».

```console
$ curl -sk -X POST https://127.0.0.1:8000/api/auth/logout -H "Authorization: Bearer $TOKEN" -i
HTTP/2 204

$ curl -sk https://127.0.0.1:8000/api/ping -H "Authorization: Bearer $TOKEN"
{"type":"about:blank","title":"Unauthorized","status":401,"detail":"Jeton absent ou invalide."}
```

**Réponse `204`**, sans corps. **Erreur** : `401` sans jeton valide — il n'y a
rien à révoquer, quand bien même on saurait qui appelle.

### 6.4 `GET /api/me` et `GET /api/ping`

`ping` est une **sonde muette sur l'identité** : elle sert à valider l'URL de
serveur lue dans le QR et à vérifier qu'un jeton vaut encore quelque chose.

```console
$ curl -sk https://127.0.0.1:8000/api/ping -H "Authorization: Bearer $TOKEN"
{"ok":true,"user":"demo-api@kadens.test"}
```

`me` décrit le compte **et l'appareil courant** :

```console
$ curl -sk https://127.0.0.1:8000/api/me -H "Authorization: Bearer $TOKEN"
{"user":{"id":4,"email":"demo-api@kadens.test","roles":["ROLE_USER"],"coach":false},
 "device":{"name":"Pixel 8","lastUsedAt":"2026-08-02T21:58:55+00:00",
           "lastBootstrapAt":null,"expiresAt":"2026-10-31T21:58:55+00:00"}}
```

`lastUsedAt` bouge à **chaque** requête, `lastBootstrapAt` seulement au
`GET /api/bootstrap` : c'est ce qui distingue « ce téléphone répond » de « ce
téléphone est à jour ». `expiresAt` est l'échéance glissante à 90 jours.

### 6.5 `GET /api/bootstrap`

Tout ce dont le téléphone a besoin pour travailler hors réseau, en une requête.
C'est l'endpoint central : ce que l'app fait hors ligne, elle le fait sur ce
qu'il a descendu.

**Paramètre de requête**

| Nom | Type | Effet |
|---|---|---|
| `since` | ISO 8601 | Delta. N'allège **que** `exercises` et remplit `deleted`. Absent = jeu complet, et `deleted` est vide (un jeu complet remplace tout, il n'y a rien à défalquer). |

**Réponse `200`**

| Clé | Contenu |
|---|---|
| `serverTime` | L'horloge du **serveur**. C'est cette valeur que le client stocke et renvoie en `since` — se fier à la pendule du téléphone ferait dépendre la synchro d'une horloge qu'on ne contrôle pas. |
| `since` | L'écho du paramètre reçu, ou `null`. |
| `exerciseLanguage` | `fr` ou `en` — la langue sous laquelle le **compte** lit les noms d'exercices (`/profile/settings`). Voir plus bas. |
| `activityColors` | `{gym, running, swimming, cycling, mobility, other}` → `#rrggbb` : la palette d'activités **complète** du compte (défaut « Vif » surchargé par `/profile/settings`), filtrée par `ActivityPalette` — une couleur sous 4,5:1 avec le blanc retombe sur le défaut. Toujours entière. Additif : un client qui l'ignore n'en souffre pas, un client qui l'adopte tolère son absence (serveur pas encore à jour) en gardant le défaut. Le téléphone en tire ses thèmes « Kadens » (accent à la couleur de la muscu). |
| `window` | `{from, to}` — J-30 → J+14. **Fait autorité** (§4.5). |
| `exercises` | La bibliothèque visible : la sienne, la globale, celle de ses coachs et de ses athlètes acceptés. |
| `schedule` | Les séances datées de la fenêtre **qui se consignent**, structure du §6.7. Voir juste en dessous. |
| `history` | Dernière performance et records (`best` en charge, `bestReps` au poids du corps) par exercice, forme du §6.6 sans `sessions`. **Toujours une liste**, jamais un objet indexé par identifiant. |
| `setups` | Les réglages de machine **du porteur du jeton**, sur la bibliothèque visible (§6.11). Toujours entiers, comme `history`. |
| `messages` | Les messages programmés **non vus** du porteur du jeton, en cours ou commençant sous 14 jours. Toujours entiers. Voir plus bas et §6.12. |
| `kondenc` | `{year, ongoing, beta, until, url}` ou `null` : le récap annuel à annoncer (#142). Voir plus bas. |
| `deleted` | `{exercises: [id], schedule: [uuid]}` — ce que la base locale doit oublier. |

**La fenêtre n'est pas tout le calendrier.** Le réalisé se logue en muscu, jamais
en cardio : une séance datée dont le programme ne contient **aucun exercice
d'activité `gym`** ne descend pas. Elle occuperait l'écran du jour sans rien
pouvoir y écrire. Trois exceptions, dans cet ordre :

1. **Une séance qui porte du réalisé descend toujours.** La fenêtre fait autorité
   (§4.5) : ce qu'elle ne contient pas est effacé côté client. Sans cette règle,
   retirer le dernier exercice de muscu d'une séance déjà faite lui supprimerait
   son réalisé.
2. **Une séance sans programme descend toujours** — séance libre du téléphone,
   coquille encore vide posée sur le web.
3. Une séance **mixte** (renforcement puis footing de retour au calme) descend :
   il suffit d'un exercice de muscu.

Corollaire client : une séance qui disparaît de la fenêtre d'un pull à l'autre
peut avoir été supprimée, déplacée hors fenêtre, **ou vidée de sa muscu**. Le
geste local est le même dans les trois cas. `GET /api/schedule/{uuid}` (§6.7), lui,
ne filtre rien : il rend ce qu'on lui désigne.

```console
$ curl -sk "https://127.0.0.1:8000/api/bootstrap" -H "Authorization: Bearer $TOKEN"
```

```json
{
  "serverTime": "2026-08-02T21:58:55+00:00",
  "since": null,
  "exerciseLanguage": "fr",
  "activityColors": { "gym": "#bd1f44", "running": "#aa5300", "swimming": "#006bbb", "cycling": "#7945ab", "mobility": "#007979", "other": "#5c5c56" },
  "window": { "from": "2026-07-03", "to": "2026-08-16" },
  "exercises": [
    {
      "id": 131,
      "name": "Abdominaux à la barre",
      "nameEn": "Hanging leg raise",
      "description": "Avec une roue ou une barre lestée au sol, rouler vers l'avant en gainant puis revenir. Travail intense du gainage.",
      "activity": "gym",
      "targetAreas": ["abs", "obliques"],
      "primaryAreas": ["abs"],
      "mediaUrl": null,
      "images": [],
      "global": true,
      "updatedAt": "2026-07-22T14:43:19+00:00"
    }
  ],
  "schedule": [],
  "history": [],
  "setups": [],
  "messages": [],
  "kondenc": null,
  "deleted": { "exercises": [], "schedule": [] }
}
```

*(`setups` et `primaryAreas` sont arrivés après cette capture ; ils sont ajoutés
ici pour que l'exemple ait la forme actuelle.)*

`primaryAreas` est le sous-ensemble de `targetAreas` que l'exercice travaille en
priorité ; les autres zones sont secondaires. Il peut y en avoir plusieurs, et la
liste n'est jamais vide dès que `targetAreas` ne l'est pas : un exercice dont le
rôle des muscles n'a jamais été précisé les rend tous principaux.

Delta d'une heure, sur le même compte — 241 exercices deviennent 0, la fenêtre
reste entière :

```console
$ curl -sk "https://127.0.0.1:8000/api/bootstrap?since=2026-08-02T21:00:00Z" -H "Authorization: Bearer $TOKEN"
```

Réponse résumée (la structure est la même que ci-dessus ; les trois tableaux sont
remplacés ici par leur **nombre d'entrées**) :

| Clé | Jeu complet | Delta d'une heure |
|---|---|---|
| `exercises` | 241 entrées | **0** |
| `schedule` | toute la fenêtre | toute la fenêtre |
| `history` | 1 entrée | 1 entrée |
| `deleted.schedule` | `[]` | `["019fc47d-16e1-7bb4-988f-6d06ce848355"]` |
| Taille | 74 651 octets | **1 514 octets** |

L'uuid listé dans `deleted` est celui d'une séance libre supprimée juste avant
(§6.9).

**`nameEn`** porte le nom anglais de l'exercice, `null` quand le nom français EST
déjà l'anglais (« Dips », « Fartlek »). Le champ est **additif** : un client qui
l'ignore continue d'afficher `name`. Un client qui l'adopte doit garder le repli
sur `name`, `nameEn` étant facultatif par construction.

**`images`** (#38) : les images qui montrent le mouvement d'un exercice de salle,
de mobilité ou « autre », dans l'ordre où elles se jouent (typiquement le
début, puis la fin), `[]` sans image. Ce sont des carrés JPEG de 1080 px, logo
Kadens compris. Chaque adresse est **absolue et signée** (`_hash`), **sans
`_expiration`** : le téléphone garde la bibliothèque et ne la reçoit de nouveau
que quand un exercice change, une URL qui expirerait mourrait chez lui sans
qu'aucun pull ne la remplace. Ce qui la révoque, c'est l'exercice : elle ne sert
que les images qu'il cite aujourd'hui (`404` sinon), et retirer ou ranger une
image change la liste, donc `updatedAt`, donc le prochain `?since` renvoie la
ligne. Elle se charge **sans** jeton (`GET /media/exercise/{id}/{file}`), comme
l'image d'un message. Additif : un client qui l'ignore n'en souffre pas ; un
client qui l'adopte tolère son absence (serveur pas encore à jour) comme `[]`.

**`exerciseLanguage`** dit sous quelle langue le compte lit ces noms. Trois
choses à savoir avant de s'en servir :

1. **Les deux libellés descendent toujours, le serveur n'en choisit aucun.** Il
   ne peut pas : `?since` allège la bibliothèque, la préférence peut changer
   entre deux pulls, et un `name` traduit à la descente resterait figé sur toutes
   les lignes que le delta ne remonte pas. Le client résout le libellé à
   l'affichage, avec le repli sur `name`.
2. **Le prescrit et le réalisé n'y échappent pas** : `blocks[].exercises[].name`
   et `log[].name` sont écrits en français, comme la bibliothèque. Le premier est
   le nom de l'exercice **vivant**, le second un snapshot. Un client bilingue
   les rerésout par `exerciseId` sur sa copie de la bibliothèque, et ne retombe
   sur le nom transporté que lorsqu'il n'a pas d'exercice à quoi le rattacher —
   la règle du web, mot pour mot (`ExerciseNaming`).
3. **Elle descend ici et pas dans `/api/me`** parce que c'est avec la
   bibliothèque qu'elle sert : le téléphone la persiste au même moment que les
   `nameEn` qu'elle gouverne. Elle est en lecture seule — l'API n'a aucun moyen
   de la changer, elle se règle dans `/profile/settings`.

Le champ n'a **pas** demandé de forçage du delta : la commande
`app:import-exercises` réécrit les lignes qu'elle renseigne, `updatedAt` se pose
donc tout seul et le prochain `?since` les remonte.

**Erreurs** : `400` si `since` n'est pas une date ISO 8601 (`?since=hier` est
refusé — le constructeur PHP l'accepterait comme « hier », ce qui produirait une
donnée plausible et fausse), `401` sans jeton.

**`setups`** ne suit pas `?since` : un réglage effacé supprime sa ligne, et
aucune pierre tombale ne le dirait à un delta. La liste part donc entière à
chaque appel, et elle **remplace** celle du client — sauf, côté client, les
réglages qu'il n'a pas encore réussi à pousser. Un client qui ne connaît pas la
clé l'ignore ; un client qui la connaît doit tolérer son absence (serveur pas
encore à jour) en ne touchant à rien.

**`messages`** : `[{id, body, mediaUrl, startsOn, endsOn}]`, triés par début.
`startsOn`/`endsOn` sont des dates seules, **bornes incluses** ; c'est le
téléphone qui décide, à sa date locale, quel message montrer, ce qui lui permet
de le faire hors réseau le jour venu. `body` est du texte brut (sauts de ligne
conservés). `mediaUrl` est une URL **absolue et signée** (`_hash`,
`_expiration`), ou `null` : elle se charge **sans** jeton, une balise image ne
porte pas d'en-tête `Authorization`, et elle expire deux jours après `endsOn`.
Le nom de fichier est dans le chemin, une image remplacée change donc d'URL. La
liste part entière et **remplace** celle du client, sauf les messages dont le
« vu » attend encore d'être poussé. Un client qui ne connaît pas la clé
l'ignore ; un client qui la connaît doit tolérer son absence en ne touchant à
rien. Le libellé interne du back-office ne sort jamais.

**`kondenc`** : l'annonce du récap annuel, qui se lit sur le site. `null` quand
il est fermé, déjà ouvert par cette personne, ou sans séance à raconter : le
client efface alors sa bannière. `until` est le dernier jour, **inclus**, à
vérifier à la date locale : un téléphone resté hors réseau ne doit pas annoncer
une page fermée. `ongoing` dit que l'année n'est pas finie. `url` est absolue, à
ouvrir telle quelle. Un client qui la connaît tolère son absence en ne touchant à
rien.

**Budget** : la réponse est tenue sous **1 Mo** et son coût en requêtes SQL ne
dépend pas du volume de données. Mesuré ci-dessus : 74,6 ko pour 241 exercices.

### 6.6 `GET /api/exercises/{id}/history`

La trajectoire d'un exercice : les **dix dernières séances** où il a été
travaillé. C'est le **seul écran de l'app qui suppose du réseau**, et c'est
assumé — le bootstrap descend déjà le dernier point et le record de toute la
bibliothèque (ce qui s'affiche en séance, hors ligne) ; dix séances par exercice
en plus feraient grossir une réponse bornée à 1 Mo pour un écran qu'on ouvre
rarement.

```console
$ curl -sk https://127.0.0.1:8000/api/exercises/106/history -H "Authorization: Bearer $TOKEN"
```

```json
{
  "exerciseId": 106,
  "last": {
    "date": "2026-08-02",
    "workingSets": 3,
    "tonnageKg": 1760,
    "topWeightKg": 80,
    "sets": [
      { "type": "normal", "count": 2, "reps": 8, "weightKg": 80, "durationSeconds": null, "firstIndex": 1, "lastIndex": 2 },
      { "type": "normal", "count": 1, "reps": 6, "weightKg": 80, "durationSeconds": null, "firstIndex": 3, "lastIndex": 3 }
    ]
  },
  "best": { "date": "2026-08-02", "type": "normal", "reps": 8, "weightKg": 80, "durationSeconds": null },
  "bestReps": null,
  "sessions": [ /* … même forme que `last`, dix entrées au plus, la plus récente d'abord */ ]
}
```

- `last` est **exactement** `sessions[0]` : même requête, même règle, aucune
  façon de se contredire. Le champ reste exposé parce que le bootstrap le donne
  déjà sous ce nom.
- `sets` est la vue **condensée** : les séries consécutives identiques sont
  fusionnées (`count`), et `firstIndex`/`lastIndex` conservent leur rang réel.
- **Périmètre** : échauffement exclu, exercice sauté exclu, statut de la séance
  non filtré (le réalisé est un fait dès qu'il est écrit), et **portée du seul
  porteur du jeton**.
- **Deux records, sur deux séries disjointes.** `best` est le record de
  **charge** : la série chargée la plus lourde (`weightKg > 0`), départagée aux
  répétitions. `bestReps` est le record **au poids du corps** : le plus de
  répétitions sur une série sans charge (`weightKg` nul ou à 0), sous la forme
  `{date, type, reps}`. Une pompe n'a que `bestReps`, un squat que `best`, une
  traction parfois les deux. Un gainage chronométré n'a ni l'un ni l'autre.
- `bestReps` est arrivé après `best` : un client doit lire son **absence** comme
  `null` (« rien à battre »), un serveur plus ancien ne l'envoie pas.
- Aucun identifiant de séance n'est renvoyé : c'est une trajectoire, pas une
  liste de liens.

**Erreurs** : `401`, et `404` pour un exercice **inconnu comme pour un exercice
invisible** — les deux rendent la même réponse. Contrairement à
`GET /api/schedule/{uuid}`, on ne distingue pas ici, et ce n'est pas la règle
inverse : ce qui décide, c'est la nature de la clé. Un `uuid` posé par le client
ne se devine pas ; un identifiant séquentiel d'exercice s'énumère, et un 403 y
dirait la taille et la composition de la bibliothèque personnelle des autres.

### 6.7 `GET /api/schedule/{uuid}`

Une séance datée seule, dans **la même structure** que celles du bootstrap : il
n'y a qu'un producteur côté serveur, donc un seul désérialiseur à écrire côté
client. Un test compare les deux corps entiers et échoue au premier écart.

```console
$ curl -sk https://127.0.0.1:8000/api/schedule/019fc483-3f9d-76af-8d5f-f789cddf78d8 \
       -H "Authorization: Bearer $TOKEN"
```

```json
{
  "uuid": "019fc483-3f9d-76af-8d5f-f789cddf78d8",
  "date": "2026-08-02",
  "status": "planned",
  "title": "Haut du corps — force",
  "freeform": false,
  "startedAt": null,
  "endedAt": null,
  "completionNotes": null,
  "feeling": null,
  "sessionRpe": null,
  "plan": null,
  "planInstruction": null,
  "blocks": [
    {
      "id": 136,
      "label": "Bloc principal",
      "role": "main",
      "rounds": 1,
      "exercises": [
        {
          "prescribedId": 325,
          "exerciseId": 106,
          "name": "Développé couché",
          "type": "sets_reps",
          "summary": "4 × 8 @ 80 kg · RPE 8",
          "groupLabel": null,
          "restSeconds": 180,
          "rpe": 8,
          "notes": "Coudes serrés, pause à la poitrine.",
          "sets": [
            { "index": 1, "type": "normal", "reps": 8, "weightKg": 80, "durationSeconds": null },
            { "index": 2, "type": "normal", "reps": 8, "weightKg": 80, "durationSeconds": null },
            { "index": 3, "type": "normal", "reps": 8, "weightKg": 80, "durationSeconds": null },
            { "index": 4, "type": "normal", "reps": 8, "weightKg": 80, "durationSeconds": null }
          ]
        }
      ]
    }
  ],
  "log": null
}
```

**À savoir sur la structure**

| Champ | Remarque |
|---|---|
| `title` | Titre vivant de la séance source, ou snapshot si la source a été supprimée, ou « Séance libre ». Toujours rempli. |
| `freeform` | `true` = séance sans programme (créée par le téléphone, ou source supprimée). `blocks` est alors `[]` — pas une erreur. |
| `plan` | `{id, title}` si la séance vient d'un plan, sinon `null`. |
| `planInstruction` | La **consigne de case** du plan (« descente lente en 3 s sur squat et fentes »), posée dans l'éditeur de plan sur la case S3 · mardi et adressée à l'athlète. Même source que le web (`PlanFlattener::planInstruction()`), texte brut sans espaces de bord. `null`, jamais `""`, quand la séance ne vient pas d'un plan, que la case a été retirée depuis ou que la note est vide. Ce n'est pas le bloc-notes privé du plan (§5), qui ne sort jamais. Champ **additif** (#128) : `minimumVersionCode` n'a pas bougé. Pas de cache à invalider : la fenêtre de séances datées part en entier à chaque bootstrap, une consigne retouchée sur le web arrive au pull suivant. |
| `blocks[].rounds` | Tours du bloc entier (circuit). Le bloc est une **section** de la séance. |
| `groupLabel` | `"A1"`, `"A2"`… pour les exercices **liés en superset** dans un bloc. Un libellé dérivé de l'ordre, jamais stocké : ne pas l'analyser pour en déduire une structure, se fier à l'égalité de préfixe. |
| `summary` | La **seule** valeur pré-formatée de l'API (« 4 × 8 @ 80 kg · RPE 8 »). Le cardio ne se saisit pas sur le mobile et ne s'y affiche qu'en lecture : réécrire la mise en forme en TypeScript pour une chaîne qu'on ne fait que peindre serait une duplication sans contrepartie. Les séries, elles, partent en valeurs brutes. |
| `sets` (prescrit) | Une entrée par série, **rang réel** dans `index`. `null` pour un type de prescription qui ne compte pas de séries (`distance_pace`, `duration`…). |
| `log` | `null` tant que rien n'a été consigné. |
| `feeling`, `sessionRpe` | Le ressenti **saisi dans Kadens** (téléphone ou web), `null` sinon : forme 1-5 (très faible → très en forme), difficulté de la séance 1-10. Pas la valeur affichée sur le web, qui retombe sur la note de la montre quand une activité Intervals est rattachée : ce que le téléphone relit est ce qu'il peut réécrire. Champs **additifs** : un client qui les ignore n'en souffre pas, et `minimumVersionCode` n'a pas eu à bouger. Ne pas confondre `sessionRpe` avec le `rpe` d'une série : c'est un jugement global porté à la fin, pas une moyenne. |

**Valeurs d'énumération**

| Enum | Valeurs |
|---|---|
| `status` | `planned`, `done`, `missed` |
| `blocks[].role` | `warmup`, `main`, `cooldown` |
| `type` (prescription) | `sets_reps`, `sets_time`, `amrap`, `for_time`, `distance_pace`, `duration` |
| `type` (série) | `warmup`, `normal`, `degressive`, `to_failure`, `drop_set` |
| `activity` | `gym`, `running`, `swimming`, `cycling`, `mobility`, `other` |
| `targetAreas`, `primaryAreas` | `chest`, `back`, `lower_back`, `traps`, `shoulders`, `biceps`, `triceps`, `forearms`, `abs`, `obliques`, `glutes`, `quadriceps`, `hamstrings`, `adductors`, `calves`, `shins`, `full_body` |

**Erreurs** : `401`, `404` (uuid inconnu), `403` (séance d'un autre — ici on
distingue, cf. §6.6).

### 6.8 `PUT /api/schedule/{uuid}`

L'upsert du réalisé : la séance est créée si l'`uuid` est inconnu, son réalisé
remplacé sinon. Le partage d'autorité est décrit au §4.1, l'idempotence au §4.2.

**Corps**

| Champ | Type | Requis | Contrainte |
|---|---|---|---|
| `uuid` | string | non | S'il est présent, il doit être **égal** à celui de l'URL. |
| `date` | `AAAA-MM-JJ` | **oui** | Utilisée à la création seulement. |
| `title` | string | non | ≤ 255. Création seulement. |
| `status` | enum | non | Seul `done` a un effet. Les autres valeurs passent la validation sans rien faire, pour qu'un client qui recopie le document reçu ne se prenne pas un 422. |
| `startedAt`, `endedAt` | ISO 8601 | non | Écrasent. |
| `completionNotes` | string | non | N'efface jamais l'existante. |
| `feeling` | int | non | 1 – 5. Écrit si présent ; `null` ou absent ne l'efface pas — seul le web retire une note. |
| `sessionRpe` | int | non | 1 – 10. Même règle. |
| `log` | tableau | non | ≤ 100 exercices. Remplace **intégralement** le réalisé. |
| `log[].exerciseId` | int | non | Doit désigner un exercice **visible**. Le rattachement à la bibliothèque est ce qui fait entrer le réalisé dans l'historique et les records. |
| `log[].name` | string | non | ≤ 255. Rempli par le serveur depuis la référence quand il manque ; **requis** si aucune référence n'est donnée. |
| `log[].sourcePrescribedId` | int | non | La ligne du programme **de cette séance** dont le réalisé découle. C'est lui, et lui seul, qui apparie prévu et fait. |
| `log[].skipped` | bool | non | Défaut `false`. Un exercice sauté est déclaré, ce n'est pas un trou. |
| `log[].notes` | string | non | Note de l'athlète sur cet exercice. |
| `log[].sets` | tableau | non | ≤ 100 séries. |
| `sets[].uuid` | UUID | **oui** | Posé par le client. Pivot de l'idempotence. |
| `sets[].type` | enum | non | Défaut `normal`. |
| `sets[].reps` | int | non | 0 – 200. |
| `sets[].weightKg` | float | non | 0 – 1000. |
| `sets[].durationSeconds` | int | non | 0 – 86 400. |
| `sets[].rpe` | int | non | 1 – 10. |
| `sets[].completedAt` | ISO 8601 | non | |

**Deux champs n'existent pas, délibérément** : `position` (l'ordre de la liste
fait foi, le serveur renumérote — deux sources pour un seul fait finissent par se
contredire) et tout champ dérivé (`tonnage`, `volume` : le serveur les
recalcule).

**Réponse `201` / `200`** : l'état persisté, relu par le même producteur que le
`GET`, plus un champ propre au `PUT` :

| Champ | Type | Sens |
|---|---|---|
| `badges` | tableau | Les badges et titres que **ce** `PUT` vient de faire gagner (#145), vide le plus souvent. Le serveur décide, l'app joue l'animation. Remis ici = célébré : le web ne le rejouera pas. |
| `badges[].key` | string | Clé stable du badge. |
| `badges[].family` | enum | `title`, `tier`, `event`, `feat` (choisit la variante d'animation). |
| `badges[].name`, `description` | string | Libellés. |
| `badges[].level` | int | Niveau atteint (1 pour un badge sans niveau, les années pour l'anniversaire). Un palier qui saute deux niveaux n'arrive qu'au plus haut. |
| `badges[].levelLabel` | string\|null | « Or · 100 séances », « 2 ans », la valeur d'un titre (« 140 kg »). |
| `badges[].league` | string | Titres seulement : la ligue. |
| `badges[].secret` | bool | Un secret **qu'on vient de trouver** (variante « le cachet se fend »). Un secret pas encore trouvé n'apparaît jamais. |
| `badges[].awardedAt` | ISO 8601 | Le moment du gain, lu sur la preuve. |
| `badges[].svg` | string\|null | Le dessin, en ligne. |
| `badges[].before` | objet\|null | Ce que l'écran montre avant le badge : `kind` (`upgrade`, la médaille du niveau d'avant ; `seal`, le cachet d'un secret) et `svg`. |
| `badges[].beaten` | string\|null | Titres seulement : la valeur battue (« 135 kg »), à rayer. |
| `badges[].next` | objet\|null | Paliers : `level`, `label` (« Légende · 250 séances ») et `progress` (0 à 1) pour la jauge. |

```console
$ curl -sk -X PUT https://127.0.0.1:8000/api/schedule/019fc483-3f9d-76af-8d5f-f789cddf78d8 \
       -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "date": "2026-08-02",
  "status": "done",
  "startedAt": "2026-08-02T16:04:00Z",
  "endedAt": "2026-08-02T17:11:00Z",
  "completionNotes": "Dernière série courte, épaule droite sensible.",
  "log": [
    { "exerciseId": 106, "sourcePrescribedId": 325, "sets": [
        { "uuid": "019fc484-0000-7000-8000-000000000001", "type": "warmup", "reps": 10, "weightKg": 40 },
        { "uuid": "019fc484-0000-7000-8000-000000000002", "type": "normal", "reps": 8, "weightKg": 80, "rpe": 7 },
        { "uuid": "019fc484-0000-7000-8000-000000000003", "type": "normal", "reps": 8, "weightKg": 80, "rpe": 8 },
        { "uuid": "019fc484-0000-7000-8000-000000000004", "type": "normal", "reps": 6, "weightKg": 80, "rpe": 9 } ] },
    { "exerciseId": 107, "sourcePrescribedId": 326, "skipped": true, "notes": "Machine occupée.", "sets": [] }
  ] }'
```

```json
{ "status": "done",
  "startedAt": "2026-08-02T16:04:00+00:00",
  "endedAt": "2026-08-02T17:11:00+00:00",
  "log": [
    { "exerciseId": 106, "name": "Développé couché", "sourcePrescribedId": 325, "position": 0, "skipped": false, "notes": null,
      "sets": [ { "uuid": "019fc484-0000-7000-8000-000000000001", "position": 0, "type": "warmup", "reps": 10, "weightKg": 40,
                  "durationSeconds": null, "rpe": null, "completedAt": null } ] },
    { "exerciseId": 107, "name": "Développé incliné à la machine convergente", "sourcePrescribedId": 326,
      "position": 1, "skipped": true, "notes": "Machine occupée.", "sets": [] }
  ] }
```

*(réponse abrégée : `name` et `position` ont été posés par le serveur, la
première série sur quatre est montrée)*

**Erreurs**

`422` — une référence invisible et un champ hors bornes, avec le chemin exact :

```console
$ curl -sk -X PUT https://127.0.0.1:8000/api/schedule/019fc47d-16e1-7bb4-988f-6d06ce848399 \
       -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
       -d '{"date":"2026-08-02","log":[{"exerciseId":999999,"sets":[
            {"uuid":"019fc47d-16e1-7d0c-988f-6d06cf23bd99","type":"normal","reps":9999}]}]}'
{"type":"about:blank","title":"Unprocessable Content","status":422,
 "detail":"Les données envoyées sont invalides.",
 "violations":[{"field":"log[0].sets[0].reps","message":"Le nombre de répétitions doit être compris entre 0 et 200."}]}
```

Avec des répétitions valides, la référence sort à son tour, et l'absence de nom
avec elle :

```json
"violations":[
  {"field":"log[0].exerciseId","message":"Exercice inconnu ou inaccessible."},
  {"field":"log[0].name","message":"Le nom de l'exercice est requis quand aucun exercice de la bibliothèque n'est référencé."}]
```

`409` — un `uuid` de série emprunté à une **autre** séance. Le corps ne dit pas
laquelle : le `detail` est générique par construction.

```json
{"type":"about:blank","title":"Conflict","status":409,"detail":"Conflit avec l'état actuel de la ressource."}
```

Plus `401`, `403` (séance d'un autre — un coach compris : il a `EDIT`, pas
`LOG`) et `422` sur un `uuid` de corps qui contredit l'URL.

### 6.9 `DELETE /api/schedule/{uuid}`

Supprime une **séance libre**, et rien d'autre. Le téléphone crée des séances
libres, il peut donc les défaire ; une séance qui porte un programme a été posée
sur le web — depuis la bibliothèque ou par un plan — et c'est là qu'elle se
retire, avec le contexte qui va avec.

```console
$ curl -sk -X DELETE https://127.0.0.1:8000/api/schedule/019fc47d-16e1-7bb4-988f-6d06ce848355 \
       -H "Authorization: Bearer $TOKEN" -i
HTTP/2 204

$ curl -sk -X DELETE https://127.0.0.1:8000/api/schedule/019fc47d-16e1-7bb4-988f-6d06ce848355 \
       -H "Authorization: Bearer $TOKEN"
{"type":"about:blank","title":"Not Found","status":404,"detail":"Ressource introuvable."}
```

Les autres appareils du compte l'apprennent au delta suivant :

```console
$ curl -sk "https://127.0.0.1:8000/api/bootstrap?since=2026-08-02T21:00:00Z" -H "Authorization: Bearer $TOKEN"
… "deleted":{"exercises":[],"schedule":["019fc47d-16e1-7bb4-988f-6d06ce848355"]}
```

**Erreurs**

| Code | Cas |
|---|---|
| `409` | La séance vient de la bibliothèque ou d'un plan. Ce n'est pas une question de droit — le propriétaire a bien le droit — c'est l'état de la ressource qui rend le geste impossible **ici**. Trois colonnes sont testées : une séance de plan dont la source a été supprimée en bibliothèque n'a pas de programme sans être libre pour autant. |
| `403` | Séance d'un autre. La garde est `LOG`, pas `DELETE` : ce que le téléphone efface, c'est du réalisé. |
| `404` | Uuid inconnu — ou déjà supprimé, ce qui rend le `DELETE` sûr à rejouer une fois qu'on traite le 404 comme un succès. |

### 6.10 `GET /api/app-version`

Ce que le serveur attend comme version d'app (KL-43). **Le seul endpoint anonyme
qui ne serve pas à obtenir un jeton** : le plancher doit se lire avant la
connexion, et le jour où l'ancien format n'est plus servi, se connecter est
précisément ce qui ne marche plus.

```console
$ curl -s http://127.0.0.1:8000/api/app-version
{"versionCode":0,"versionName":"0.0.0","minimumVersionCode":0,"apkUrl":null,
 "storeUrl":"https:\/\/store.antoninpamart.fr","installUrl":"http:\/\/127.0.0.1:8000\/app"}
```

Réponse **réellement obtenue le 5 août 2026**, sur un serveur local servi en
clair — d'où l'absence de `-k`, et un `installUrl` en `http`. Aucun jeton dans la
commande : c'est le contrat, pas un raccourci.

| Champ | Rôle |
|---|---|
| `versionCode` | La dernière version **publiée**, au sens Android (`android.versionCode`). Supérieure à la sienne : proposer une mise à jour, sans jamais l'imposer. |
| `versionName` | Son numéro lisible, sans le `v` du tag. À afficher plutôt que le `versionCode`. |
| `minimumVersionCode` | Le **plancher supporté**. En dessous, le client doit s'arrêter : c'est la seule porte de sortie prévue si le format de synchronisation change, et il ne monte qu'à cette occasion. |
| `apkUrl` | L'APK en téléchargement direct, ou `null` tant que rien n'est publié. Secours : il installe, il ne prévient de rien ensuite. |
| `storeUrl` | Le dépôt TNTStore, qui ne référence que les releases GitHub et n'héberge aucun binaire. |
| `installUrl` | La page d'installation du site (`/app`), en absolu. C'est ce qu'un bandeau de mise à jour ouvre. |

**Zéro veut dire « rien de publié »**, et c'est l'élément neutre des deux
comparaisons : rien n'est plus récent que soi, rien n'est sous le plancher. Un
client n'a donc aucun cas particulier à écrire pour l'état d'avant la première
release.

Trois règles côté client :

1. **Appeler sans en-tête `Authorization`** (§1). L'endpoint est anonyme, mais un
   `Bearer` périmé ferait échouer la requête avant le contrôleur.
2. **Persister la réponse.** Un plancher qui ne tiendrait que le temps d'un appel
   réussi disparaîtrait au premier lancement hors réseau, c'est-à-dire là où il
   protège.
3. **Ne rien bloquer faute de réponse.** Ne pas savoir n'est pas « trop vieux ».

Les deux nombres sont **déclarés** côté serveur (`config/services.yaml`), pas lus
chez GitHub à chaque appel : cet endpoint doit répondre même quand le tiers qui
héberge les binaires ne répond pas.

### 6.11 `PUT /api/exercises/{id}/setup`

Les **réglages de machine** du porteur du jeton sur un exercice : un bloc de
texte libre (« dossier : 5, jambe : 1 »), une note par pratiquant et par
exercice, qui se relit d'une séance à l'autre. Ce n'est ni `log[].notes` (ce qui
s'est passé **une** séance) ni la consigne du programme (`blocks[].exercises[].notes`).

**Corps**

| Champ | Type | Requis | Contrainte |
|---|---|---|---|
| `text` | string | non | ≤ 2 000 caractères. Le texte **entier**, qui remplace le précédent. Les espaces de bord sont retirés. `null`, vide ou blanc : le réglage est **supprimé**. |

**Réponse `200`**, toujours, avec l'état persisté — même forme qu'une entrée de
`setups` dans le bootstrap :

```json
{ "exerciseId": 106, "text": "dossier : 5\njambe : 1", "updatedAt": "2026-10-20T18:02:11+00:00" }
```

Après un effacement, `text` et `updatedAt` valent `null` :

```json
{ "exerciseId": 106, "text": null, "updatedAt": null }
```

*(Formes reprises de `tests/Controller/ApiExerciseSetupTest.php`, pas d'un
`curl` contre le serveur de développement.)*

- **Rejouable.** Le même texte envoyé deux fois rend le même état, horodatage
  compris ; effacer ce qui n'existe pas rend `200`. Une file de mutations peut
  donc le rejouer après une réponse perdue.
- **La dernière écriture arrivée gagne.** Il n'y a qu'un auteur par ligne, il
  n'y a pas de fusion.
- **La garde est `VIEW`**, pas `EDIT` : on écrit sa propre ligne à côté de
  l'exercice, on ne modifie pas l'exercice. Un athlète règle la machine d'un
  exercice global ou de l'exercice maison de son coach.
- **Privé à son auteur**, coach compris : le bootstrap d'un coach ne contient
  pas les réglages de ses athlètes.

**Erreurs** : `401`, `404` pour un exercice **inconnu comme invisible** (même
règle et même raison qu'au §6.6), `422` + `violations` sur un texte trop long.

### 6.12 `PUT /api/messages/{id}/seen`

Marque un message programmé comme vu par le porteur du jeton. La mémoire est
**la même que sur le web** : fermer la modale d'un côté la retire de l'autre, et
le message quitte `messages` au bootstrap suivant.

Pas de corps. **Réponse `204`**, vide.

- **Rejouable.** Marquer vu deux fois rend `204` deux fois, sans effet de plus.
  Une file de mutations peut le rejouer après une réponse perdue.
- **Ni les dates ni l'état actif n'entrent en compte** : un message vu la
  veille de sa désactivation reste vu.

**Erreurs** : `401`, `404` pour un message **inconnu ou adressé à quelqu'un
d'autre** : l'identifiant est séquentiel, un `403` dirait qu'il existe.

---

### 6.13 `GET /api/badges`

La vitrine des badges du porteur du jeton (#145), la même que l'onglet
« Badges » du profil web : titres de ses ligues, badges gagnés, badges publics à
gagner, nombre de secrets restants. Les dessins sont **en ligne** (`svg`).

Hors du bootstrap parce qu'elle pèse (les dessins) et ne bouge qu'au gain d'un
badge : la réponse porte un **`ETag`**. Le client le garde et le renvoie en
`If-None-Match` ; tant que rien n'a changé, la réponse est un **`304`** sans
corps, et il garde sa copie locale.

| Champ | Type | Sens |
|---|---|---|
| `enabled` | bool | `false` tant que les badges ne sont pas lancés : rien d'autre dans la réponse, rien à afficher. |
| `titlesHeld`, `secretsLeft` | int | Titres détenus ; secrets pas encore trouvés (un nombre, jamais un nom). |
| `seal` | string\|null | Le cachet de cire générique d'un secret, à répéter `secretsLeft` fois. |
| `leagues[]` | objet | `name`, `active` (trois membres au moins), `titles[]` (`key`, `name`, `description`, `state` : `mine` / `beat` / `vacant`, `holder`, `value`, `since`, `svg`), `former[]` (`name`, `value`, `since`, `until`). |
| `earned[]` | carte | Les badges gagnés, à leur plus haut niveau. |
| `locked[]` | objet | `family` (libellé) et `badges[]` (cartes) : les badges publics pas encore gagnés. |

Une **carte** : `key`, `family`, `name`, `description`, `earned`, `level` (0 pour
un badge à gagner), `label` (« Or · 14.11.26 », « 25 séances », « À gagner »),
`date`, `levels[]` (`label`, `date` ou `null`), `progress` (`current`, `next`,
`ratio` de 0 à 1, ou `null`), `svg`.

### 6.14 `GET /api/planning`

De quoi composer un plan hors réseau, en une réponse. Son client est **Kadens
Plan** (`kadens-android`), pas Kadens Live : le bootstrap (§6.5) ne porte ni la
bibliothèque de séances ni le cardio. Réponse toujours entière.

`?athlete=<id>` rend le passé, les objectifs et les zones de cet athlète à la
place des siens. `404` si on ne le suit pas.

| Champ | Type | Sens |
|---|---|---|
| `exerciseLanguage` | `fr`\|`en` | La langue des noms d'exercices choisie sur le site. Le client choisit entre `name` et `nameEn`. |
| `bodySilhouette` | `male`\|`female` | La silhouette choisie sur le site. |
| `exercises[]` | objet | La bibliothèque : `id`, `key`, `name`, `nameEn`, `activity`, `targetAreas`, `primaryAreas`, `description`, `videoUrl`, `imageUrl` (signée, elle expire), `mine` (modifiable par ce compte), plus le passé : `timesDone`, `last`, `best`, `bestReps` (§6.6, ou `null`). |
| `sessions[]` | objet | La bibliothèque de séances, la sienne et celle de ses athlètes : une **séance rangée** (§6.16), plus `timesDone` et `offProgram[]`. |
| `planSessions[]` | objet | Même forme : une séance par titre parmi celles qui ne vivent que dans un plan. À recopier, pas à modifier. |
| `plans[]` | objet | `id`, `name`, `revision`, `calendarStamp`, `athlete`. Le client ne relit (§6.15) que les plans dont l'un de ces champs a changé. |
| `goals[]` | objet | Les objectifs à venir : `id`, `title`, `date`. |
| `athletes[]` | objet | Les athlètes suivis : `id`, `name`. |
| `heartRateZones[]` | objet | `zone` (1 à 5), `min`, `max`, en battements par minute. |
| `feedUrl` | chaîne\|`null` | Le lien d'abonnement à l'agenda, s'il existe. |

`key` est l'identité d'un exercice partout ci-dessous : la clé d'import, ou
l'`uuid` d'un exercice maison. `timesDone` d'une séance se compte par titre, car
chaque case d'un plan porte sa propre copie. `offProgram` : ce qui a été fait en
plus la dernière fois.

**`POST /api/calendar/feed`** crée le lien d'agenda ou le remplace, et rend
`{"feedUrl": "…"}`. L'ancien lien ne marche plus.

### 6.15 `/api/plans/{uuid}`

Un plan se lit et s'écrit **entier** : le client l'édite hors réseau et n'a pas
de suite de gestes à rejouer. C'est lui qui crée l'`uuid`.

**`GET`** rend le plan :

```json
{
  "id": "0198…", "athlete": null, "name": "Bloc force",
  "description": "", "notes": "", "goals": [3],
  "weeks": [{"days": [[{"id": "0198…", "title": "Push", "note": "", "lineage": "0198…",
    "description": "", "notes": "",
    "blocks": [{"role": "main", "rounds": 1, "label": "", "exercises": [
      {"exercise": "bench-press", "type": "sets_reps", "sets": 4, "reps": 6, "weightKg": 80,
       "restSeconds": 120, "rpe": 8, "linked": false, "detailed": []}]}],
    "calendar": {"date": "2026-12-28", "status": "planned", "done": []}}], [], [], [], [], [], []]}],
  "server": {"revision": "9f1c…", "calendarStamp": "…", "shareUrl": null, "startsOn": "2026-12-28"}
}
```

- `athlete` : l'athlète à qui appartient le plan, `null` si c'est le sien.
- `id` d'une séance est celui de la **case**. `lineage` est la séance de
  bibliothèque dont elle est une copie.
- `linked` : enchaîné avec la ligne du dessus (superset). `detailed` : les séries
  une à une, quand elles ne se valent pas.
- `calendar` et `server` se lisent, ils ne s'écrivent pas.
- `calendar.done[]` : le réalisé d'une séance faite, vide si elle l'a été sans détail.
  `exercise`, puis `rank` (la combientième ligne de cet exercice dans la séance,
  `null` s'il a été fait en plus), `lines[]` (chaque série de travail : `type`,
  `reps`, `weightKg`, `durationSeconds`) et un résumé (`sets`, et les valeurs les plus
  répétées). Un exercice prévu et absent de la liste n'a pas été fait. Une sortie
  importée n'a pas de `lines` : c'est un total (`distanceMeters`, `durationSeconds`),
  posé sur le premier exercice de son activité.
- `server.calendarStamp` change aussi quand un réalisé est corrigé après coup.
- `notes` est le bloc-notes privé : vide pour le coach, et ce que le coach renvoie
  ne l'efface pas.

**`PUT`** crée ou remplace : `{"plan": {…}, "baseRevision": "9f1c…"}`.
`baseRevision` est la version que le client a modifiée, absente pour un plan
neuf. Réponse : le plan relu.

| Code | Quand |
|---|---|
| `404` | `baseRevision` est donnée mais le plan n'existe plus : il a été supprimé ailleurs. |
| `409` | Le plan a changé sur le site depuis `baseRevision`. Rien n'est écrit : au client de demander quelle version garder. |
| `422` | Contenu refusé (exercice inconnu, athlète non suivi…). `detail` est affichable. |

Un envoi rejoué à l'identique répond `200` sans rien écrire, même si sa première
réponse s'est perdue : la `revision` est une empreinte du contenu, pas un compteur.
Une séance déjà faite garde son réalisé quoi qu'il arrive au plan.

| Route | Corps | Effet |
|---|---|---|
| `DELETE` | | Supprime le plan. `204`. |
| `POST …/calendar` | `{"startsOn": "2026-12-28"}` | Place le plan. Déjà placé, il garde ses dates et ne reçoit que ses nouvelles séances. |
| `DELETE …/calendar` | | Retire ses séances du calendrier, **réalisé compris**. |
| `POST …/share`, `DELETE …/share` | | Ouvre ou coupe le lien public. |
| `POST …/give` | `{"athlete": 4, "keep": true}` | Une copie chez l'athlète, ou le plan lui-même si `keep` est faux. `204`. |
| `GET …/export` | | Le classeur `.xlsx`. |

**Le coach** lit, écrit, supprime, exporte et place le plan de son athlète, dans
l'agenda de l'athlète. Le retirer du calendrier, le partager ou le donner est
réservé au propriétaire : `403`.

### 6.16 `/api/workouts/{uuid}`

Les séances de la bibliothèque, avec les mêmes règles et les mêmes codes. La copie
que porte une case de plan n'existe pas ici : elle s'écrit avec son plan (`404`).

`GET` et `PUT` rendent une **séance rangée** : `{"session": {…}, "athlete": null,
"revision": "…", "shareUrl": null}`. Le `PUT` attend `{"session": {…},
"baseRevision": "…", "athlete": 4}` ; `session.id` doit être l'`uuid` de
l'adresse, `athlete` ne sert qu'à la création.

`POST …/calendar` attend `{"date": "2026-12-26", "done": true}` et rend `204`.
`done` note la séance comme faite. Il est ignoré à une date future, et quand c'est
le coach qui place : il programme, il ne note pas à la place de l'athlète. Il n'y a
pas de `DELETE …/calendar` : la séance datée se retire par §6.9.

### 6.17 `/api/exercises/{uuid}`

`PUT` crée ou corrige un exercice maison : `name`, `nameEn`, `activity`,
`targetAreas`, `primaryAreas` (compris dans `targetAreas`), `description`,
`videoUrl`. `204`. Un exercice importé se corrige dans son fichier : `403`.

`PUT …/image` remplace la photo de couverture : `{"jpeg": "<base64>"}`, 3 Mo au
plus. `204`.

## 7. Limites connues

**Les horodatages à décalage non nul sont mal stockés.** Un `startedAt`,
`endedAt` ou `completedAt` envoyé avec un décalage autre que `Z` voit son heure
murale conservée et son décalage **perdu** : `2026-08-02T18:04:00+02:00` est
relu `2026-08-02T18:04:00+00:00`, soit un instant absolu décalé de deux heures.
Les durées restent justes (les deux bornes glissent ensemble), l'instant ne
l'est pas.

> **Contournement côté client, à appliquer dès maintenant : envoyer tous les
> horodatages en UTC (`…Z`).** Vérifié — `2026-08-02T16:04:00Z` est relu
> `2026-08-02T16:04:00+00:00`, à l'identique.

Cause : le décalage n'est pas normalisé avant persistance, et Doctrine écrit
l'heure telle qu'elle est portée par l'objet. Le correctif tient en une
normalisation à la lecture de la charge utile, mais il change le comportement
d'un endpoint déjà livré (KL-16) : il relève d'un ticket à part, pas de la
documentation.

---

## 8. Vérifier ce document

Les gardes décrites ici sont tenues par des tests, pas par la bonne volonté :

| Fichier | Ce qu'il garde |
|---|---|
| `tests/Controller/ApiEndpointMatrixTest.php` | La matrice de **tous** les endpoints : anonyme / expiré / révoqué → 401, nominal → 2xx, aucun cookie, aucune fuite du bloc-notes privé, ressource d'un tiers refusée. |
| `tests/Controller/ApiAuthenticationTest.php` | Le pare-feu, l'ordre des firewalls, l'expiration glissante, le stockage haché. |
| `tests/Controller/ApiAuthEndpointsTest.php` | Connexion, déconnexion, `/api/me`, le 401 uniforme, le limiteur. |
| `tests/Controller/ApiPairingTest.php` | L'appairage : usage unique, expiration, le compte qui vient du code. |
| `tests/Controller/ApiBootstrapTest.php` | Le delta, la fenêtre, les pierres tombales, le budget de 1 Mo. |
| `tests/Controller/ApiScheduleTest.php` | La lecture, l'upsert, l'idempotence à trois envois, le partage d'autorité, le ressenti jamais effacé par le silence. |
| `tests/Controller/ApiExerciseHistoryTest.php` | L'historique : périmètre, bornage, portée. |
| `tests/Controller/ApiExerciseSetupTest.php` | Les réglages de machine : aller-retour avec le bootstrap, effacement, rejeu, portée privée, 404 sur un exercice invisible. |
| `tests/Controller/ApiPlanningTest.php` | `GET /api/planning` : contenu, passé d'un athlète, version des plans. |
| `tests/Controller/ApiPlanTest.php` | Plans, séances et exercices écrits par le client : rejeu, conflit, réalisé intact, droits du coach, notes privées. |
| `tests/Controller/ApiErrorResponseTest.php` | La forme RFC 9457 et l'absence de fuite interne. |
| `tests/Controller/ApiAppVersionTest.php` | `GET /api/app-version` : répond sans jeton (l'inverse de la matrice, d'où un fichier à part), refuse quand même un `Bearer` inconnu, ne pose aucun cookie. |

```console
$ php vendor/bin/phpunit tests/Controller
```
