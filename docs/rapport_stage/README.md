# Rapport de stage d'été — Intelligent ERP

Projet LaTeX du rapport de stage (SESAME University, cycle ingénieur en informatique).

## Compilation

- **Overleaf** : importer le ZIP (*New Project → Upload Project*). Compilateur : **pdfLaTeX** (Menu → Settings → Compiler). Le fichier principal est `main.tex`. La bibliographie utilise BibTeX (`bibliography.bib`, style `plain`) ; Overleaf l'exécute automatiquement.
- **En local** :
  ```
  pdflatex main
  bibtex main
  pdflatex main
  pdflatex main
  ```

Packages principaux : babel (french, english), newtxtext, beramono, tcolorbox, titlesec, fancyhdr, tocloft, booktabs, tabularx, longtable, pdflscape, hyperref. Tous sont disponibles sur Overleaf (TeX Live complet).

## Structure

```
main.tex                 préambule, ordre des parties
bibliography.bib         références (BibTeX)
frontmatter/             page de garde, remerciements, résumé,
                         abréviations, glossaire
chapters/                introduction générale, chapitres 1 à 5, conclusion
appendices/annexes.tex   extraits d'API, outils de l'agent, installation
diagrams/src/            sources PlantUML (*.puml) + style commun (_style.iuml)
diagrams/architecture/   architecture, composants, déploiement (PDF vectoriel)
diagrams/uml/            cas d'utilisation, classes, séquences, états, activité (PDF)
diagrams/database/       schémas entité-association (PDF)
images/screenshots/      captures de l'application réelle (10/12/2026)
images/logos/            logos SESAME et Provesta (repris du rapport de référence)
```

## Régénérer les diagrammes

Les PDF de `diagrams/` sont produits à partir des sources PlantUML (Java 11+ requis) :

```
cd diagrams/src
java -jar plantuml.jar -charset UTF-8 -tpdf architecture.puml composants.puml deploiement.puml -o ../architecture
java -jar plantuml.jar -charset UTF-8 -tpdf erd_*.puml -o ../database
java -jar plantuml.jar -charset UTF-8 -tpdf cas_utilisation.puml classes_*.puml seq_*.puml etats_*.puml activite_requete.puml -o ../uml
```

## Provenance des contenus

- Les informations techniques proviennent du code source de l'application.
- Les captures d'écran ont été prises sur l'application réelle, lancée avec Docker à partir d'une copie du projet et des jeux de démonstration fournis (`DemoSeeder`, `erp:seed-showcase`). Les captures de l'assistant (11/12/2026) montrent la version améliorée : réponses diffusées et mises en forme.
- Les résultats de tests (367 tests, 1 044 assertions, dont 5 nouveaux pour la diffusion de l'assistant) ont été obtenus en exécutant `php artisan test` dans le conteneur du projet.
- Encadrant professionnel : M. Tarek Gharbi ; directeur général de Provesta : M. Walid Sammoud.
