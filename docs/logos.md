# Logos Kadens

Le standard commun aux quatre produits. Planche visuelle, avec les cotes et les
déclinaisons : <https://claude.ai/artifact/4fLTx7kizjTmKHXqHEkC5D>.

**Ne jamais redessiner ni approcher un logo** : partir des tracés de ce fichier,
ou des SVG de `docs/logos/` dans le dépôt `kadens`.

## Les quatre logos

| Produit      | Lettre | Trait     | Encre     | Fond      |
| ------------ | ------ | --------- | --------- | --------- |
| Kadens, site | K      | `#FD5B04` | `#282828` | `#FFFFFF` |
| Kadens Live  | K      | `#FF0000` | `#000000` | `#FFFFFF` |
| Kadens Watch | K      | `#FF0000` | `#FFFFFF` | `#000000` |
| Kadens Plan  | P      | `#FF0000` | `#000000` | `#FFFFFF` |

Le **trait** est la barre qui part du pied gauche, l'**encre** les autres pièces.
Ces couleurs ne valent que pour les logos : le rouge de l'interface reste
`--color-primary`.

## La taille

On règle la **hauteur** de la lettre, jamais sa largeur : le P est plus étroit que
le K et sortirait plus grand. La lettre est centrée sur sa boîte réelle.

| Usage                                        | Hauteur de la lettre |
| -------------------------------------------- | -------------------- |
| Image affichée en entier                     | 60 % du côté         |
| Jusqu'à 48 px : favicon, en-tête, notification | 69 % du côté       |
| Couche avant ou monochrome d'Android         | 40 % du côté         |
| Icône web « maskable »                       | 48 % du côté         |

Les deux dernières reviennent à 60 % de ce que le système laisse voir.

## La construction

Pour une lettre haute de 100, le K est large de 125,5 et le P de 118,5. La lame de
gauche est la même pièce dans les deux. Le trait monte à 46° et mesure 34 de large
à l'horizontale. L'écart entre la lame et le trait est de 7.

## Les règles

- Les coins de l'icône restent droits dans le fichier : c'est le système qui arrondit.
- En une couleur (icône à thème, notification), toutes les pièces prennent la même
  teinte. Les écarts suffisent à lire la lettre.
- Sur un fond sombre, l'encre passe en blanc et le trait garde sa couleur (l'écran de
  démarrage de Live en thème sombre, par exemple).
- Les traits de vitesse sont réservés au K du site, en grand (écran de démarrage).

## Les tracés

Changer les couleurs selon le tableau. Pour un fond transparent, retirer le `<rect>`.

Le K, ici aux couleurs de Kadens Live :

```svg
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
  <rect width="512" height="512" fill="#FFFFFF"/>
  <path fill="#000000" d="M159.39,132.81A45.69,45.69 0 0 1 202.37,102.47L262.38,102.4A3.3,3.3 0 0 1 265.53,106.68L238.51,193.12A1.88,1.88 0 0 1 238.08,193.86L81.76,358.5A1.41,1.41 0 0 1 79.41,357.06Z"/>
  <path fill="#FF0000" d="M336.92,113.33A34.39,34.39 0 0 1 361.82,102.61L444.25,102.52A4.47,4.47 0 0 1 447.48,110.11L172.03,395.07A47.1,47.1 0 0 1 138.27,409.44L68.93,409.6A5.65,5.65 0 0 1 64.82,400.06Z"/>
  <path fill="#000000" d="M313.53,276.54A4.95,4.95 0 0 1 320.75,276.79L425.92,397.69A7.07,7.07 0 0 1 420.59,409.39L331.94,409.39A30.15,30.15 0 0 1 309.08,398.9L257.08,338.43A4.24,4.24 0 0 1 257.3,332.66Z"/>
</svg>
```

Le P de Kadens Plan :

```svg
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
  <rect width="512" height="512" fill="#FFFFFF"/>
  <path fill="#000000" d="M170.21,132.95A45.7,45.7 0 0 1 213.2,102.6L273.24,102.52A3.3,3.3 0 0 1 276.39,106.81L249.35,193.27A1.88,1.88 0 0 1 248.92,194.01L92.57,358.7A1.41,1.41 0 0 1 90.21,357.25Z"/>
  <path fill="#FF0000" d="M79.68,409.6A5.65,5.65 0 0 1 75.58,400.06L225.68,241.8A2.83,2.83 0 0 1 227.73,240.92L315.39,240.92A22.62,22.62 0 0 0 336.67,225.98L345.51,201.48A22.62,22.62 0 0 0 324.24,171.19L281.67,171.19A2.83,2.83 0 0 1 278.97,167.52L298.56,104.72A3.3,3.3 0 0 1 301.71,102.4L367.32,102.4A70.67,70.67 0 0 1 433.8,197.07L409.99,263.03A70.67,70.67 0 0 1 343.51,309.71L267.5,309.71A3.77,3.77 0 0 0 264.79,310.86L183.13,395.25A47.12,47.12 0 0 1 149.27,409.6Z"/>
</svg>
```

## Où vivent les fichiers

| Produit | Fichiers                                                                 | Fabriqués par                                          |
| ------- | ------------------------------------------------------------------------ | ------------------------------------------------------ |
| Site    | `public/pwa/`, `assets/icons/kadens-mark.svg` (en-tête)                    | `tools/build-pwa-icons.php` ; le SVG vient d'ici       |
| Live    | `kadens-mobile/assets/images/`                                           | le même script, puis `npm run sync:icons`              |
| Watch   | `kadens-watch/resources*/drawables/launcher_icon.png`, 56 et 54 px       | exportés du SVG, sur fond transparent                  |
| Plan    | `kadens-android/app/src/main/res/drawable/ic_launcher_*.xml`             | les tracés, dans une couche de 108                     |

Une image de `public/pwa/` qui change demande d'incrémenter `CACHE` dans
`public/sw.js` : le service worker les sert depuis son cache.
