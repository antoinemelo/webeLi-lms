# Bibliothèques de présentation locales

- Bootstrap 5.3.8 — licence MIT — <https://getbootstrap.com/>
- Bootstrap Icons 1.13.1 — licence MIT — <https://icons.getbootstrap.com/>
- Phosphor Icons — police Regular du paquet web 2.1.2 et catalogue de core 2.1.1. Les fichiers locaux comprennent les 1 512 pictogrammes et leur licence MIT. <https://github.com/phosphor-icons/core>
- PDF.js 5.4.624 — licence Apache 2.0 — <https://mozilla.github.io/pdf.js/>

Ces fichiers sont servis localement pour conserver une interface rapide et utilisable hors ligne. Les versions sont volontairement figées ; toute mise à jour doit être suivie d’un contrôle visuel mobile et d’un changement de version du cache dans `public/sw.js`.

Ce dossier public fait toujours partie de l’application et des publications Git. Il est indépendant du dossier Composer `./vendor/` ou `../vendor/` utilisé côté PHP et ne doit pas y être déplacé.
