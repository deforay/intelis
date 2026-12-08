---
description: Tester jusqu'à 4 échantillons de crachats sur une seule cartouche GeneXpert MTB/RIF Ultra, et enregistrer les résultats dans InteLIS.
audience: [lab-staff]
module: [tb]
type: how-to
reviewed: 2026-12-08
reviewed_against: 5.8.8
---
# Tester des échantillons TB groupés sur GeneXpert

Tester jusqu'à 4 échantillons de crachats sur une seule cartouche GeneXpert
MTB/RIF Ultra. Si le pool est négatif, chacun de ses échantillons est négatif.
Sinon, chaque échantillon est testé à nouveau sur sa propre cartouche.

## Avant de commencer

- InteLIS 5.7.90 ou une version ultérieure
- Le GeneXpert relié par l'[outil d'interface](../guides/setting-up-interfacing-tool.md)
- Des échantillons [enregistrés](register-a-request.md), reçus au laboratoire
  et non rejetés
- La permission de gérer les lots
- **Enregistrer un pool GeneXpert négatif sur chacun de ses échantillons**
  réglé sur **Oui** sur le STS, dans le panneau **Réglages TB** de **ADMIN →
  Paramètres → Configuration générale**. L'administrateur du STS le règle, et
  seulement si le programme national accepte les tests en pool pour la
  validation des résultats. Tant qu'il est sur **Non**, un pool négatif ne
  donne aucun résultat et il faut saisir **MTB not detected** à la main sur
  chaque échantillon.

Suivre les directives nationales sur les échantillons qui peuvent être groupés
et sur la préparation d'une cartouche groupée.

## Créer le lot groupé

1. Aller à **TUBERCULOSE → Gestion des demandes → Gérer le lot**.
2. Sélectionner **Créer un nouveau lot**.
3. Choisir le GeneXpert dans **Plateforme de test**.
4. Passer les échantillons dans le lot à droite.
5. Sélectionner **Enregistrer et suivant**.
6. Dans **Regroupement des crachats GeneXpert**, choisir la taille du pool,
   par exemple **4 échantillons par pool**.
7. Faire glisser les échantillons dans l'ordre de regroupement. Chaque
   échantillon affiche son pool, par exemple **Pool 1**.
8. Sélectionner **Save**.
9. Dans la liste **Gérer le lot**, sélectionner **PDF du lot** pour le lot.
10. Imprimer la feuille de travail.

Une fois la feuille imprimée, ou dès qu'un pool a un résultat, les pools ne
peuvent plus changer. Le lot ne peut
plus non plus être renommé ni supprimé. Mettre tout autre échantillon dans un
nouveau lot.

??? question "Si un échantillon affiche Tester individuellement"

    L'échantillon faisait déjà partie d'un pool, ou c'est le dernier restant.
    Il passe sur sa propre cartouche avec son propre code d'échantillon.

## Passer chaque cartouche

La feuille de travail a une ligne par cartouche. Pour chaque ligne :

1. Préparer la cartouche. Une ligne **POOL-** contient tous les échantillons
   qu'elle liste. Toute autre ligne contient un seul échantillon.
2. Écrire le code de la ligne sur la cartouche.
3. À la demande de l'ID d'échantillon sur le GeneXpert, scanner le code-barres
   de la ligne.

Une ligne **Contrôle** n'a pas de code-barres. Passer le contrôle comme le
décrit la procédure opératoire du GeneXpert.

En cas de saisie au clavier, recopier chaque caractère, y compris **POOL-**.

## Agir selon le résultat

L'outil d'interface envoie chaque résultat à InteLIS, qui l'applique à chaque
échantillon du pool.

=== "Pool négatif"

    Chaque échantillon du pool reçoit **MTB not detected**, avec le
    commentaire **Pool POOL-… NOT DETECTED, pooled with** suivi des codes des
    autres échantillons.

    1. Ouvrir chaque échantillon dans **Saisir le résultat manuellement**.
    2. Compléter le résultat comme pour tout autre échantillon.
    3. [Vérifier et approuver](approve-results.md) le résultat.

=== "Pool positif, trace, invalide ou en erreur"

    InteLIS n'enregistre aucun résultat sur les échantillons et les retire du
    lot.

    1. Aller à **TUBERCULOSE → Gestion des demandes → Gérer le lot**.
    2. Sélectionner **Créer un nouveau lot**.
    3. Passer les échantillons dans le lot. Chacun indique **Pool non négatif :
       tester individuellement**.
    4. Passer chaque échantillon sur sa propre cartouche, avec son propre code
       d'échantillon.

    InteLIS ne regroupe plus jamais ces échantillons.

??? failure "Si aucun échantillon du pool n'a de résultat"

    Vérifier l'ID d'échantillon dans le rapport de test du GeneXpert. S'il ne
    correspond pas au code du pool, le résultat n'a pas pu être rattaché.

    Si le code du pool est correct et que le pool était négatif, vérifier le
    paramètre dans [Avant de commencer](#avant-de-commencer). Saisir **MTB not
    detected** à la main sur chaque échantillon.

    Sinon, un échantillon du pool est rejeté ou a déjà un résultat final.
    Tester chaque échantillon du pool seul.

## Vérifier que la série est terminée

- Chaque échantillon d'un pool négatif a **MTB not detected**.
- Chaque échantillon d'un pool non négatif affiche **Cet échantillon faisait
  partie du pool GeneXpert …, qui n'était pas négatif. Tester cet échantillon
  seul.** sur sa page de résultat.
- Chaque cartouche de la feuille de travail a un résultat.
