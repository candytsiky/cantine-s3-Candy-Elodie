# Journal IA : ETU005076

- **Nom et prénom** : RABIBISON Nambinintsoa Tsiky Mihajatiana Candy
- **Numéro d'étudiant** : ETU005076

## Usages de l'IA

| N° | Date | Outil | Demande (résumé) | Réponse : gardée, modifiée ou rejetée (pourquoi) | Vérification faite | Hash du commit |
|---|---|---|---|---|---|---|
| 1 | 2026-12-18 | Gemini | Déblocage `git push`, jeton d'accès et structure du dépôt | **Gardée.** Étapes appliquées dans le terminal. | `main -> main` confirmé sur GitHub | edcc81e |
| 2 | 2026-12-18 | Gemini | Périmètre de T1 (`POST /reserver` sans mélanger R3-R8) | **Modifiée.** Recadrage pour ne commiter que la part du rôle A. | Vérification de `git status` et `git log` | <hash-t1> |
| 3 | 2026-12-18 | Gemini | Lire les champs POST Flight et valider R1/R2 (dates AAAA-MM-JJ) | Modifiee : ajout de la verification stricte `Y-m-d` pour rejeter les dates invalides. | Tests manuels apres `php bin/init-db.php` | <hash-t2> |

## Bilan personnel

- Une réponse de l'IA que j'ai trouvée fausse ou incomplète, et comment je l'ai vu : melange de code 
- Une partie de mon code que je sais expliquer sans l'aide de l'IA :  `git add` / `git commit` / `git push`.