---
description: Ajouter, retirer et situer les entrées des listes déroulantes des formulaires de demande de chaque module, et configurer un test personnalisé.
audience: [lab-admin, system-admin]
module: [all]
type: how-to
reviewed: 2026-11-20
reviewed_against: 5.8.10
---

# Entretenir les listes du formulaire de demande

Ajouter, corriger et retirer les options des listes déroulantes des
formulaires de demande. Chaque module a ses propres listes. Quelques listes sont
partagées par tous les modules.

Une option introuvable sur le formulaire de demande est presque toujours
inactive, ou a été ajoutée sous un autre module.

## Avant de commencer

- Un compte avec des droits d'administrateur

## Où se trouve chaque liste

**ADMIN → Paramètres des tests** a son propre menu à gauche. Il montre chaque
test actif sur l'installation, avec les listes de ce test. Le menu reste
affiché sur chaque page de liste. Pour en sortir, sélectionner **Retour
au menu principal** en haut.

| Test | Listes |
| --- | --- |
| Charge virale du VIH | Types d'échantillons, Motifs de test, Résultats, Motifs de rejet, Raisons de l'échec des tests, Mesures correctives recommandées, Régime ART |
| EID | Types d'échantillons, Motifs de test, Résultats, Motifs de rejet, Mesures correctives recommandées |
| COVID-19 | Types d'échantillons, Motifs de test, Résultats, Motifs de rejet, Mesures correctives recommandées, Comorbidités, Symptômes, Kits de test QC |
| Hépatite | Types d'échantillons, Motifs de test, Résultats, Motifs de rejet, Comorbidités, Facteurs de risque |
| Tuberculose | Types d'échantillons, Motifs de test, Résultats, Motifs de rejet, Mesures correctives recommandées |
| CD4 | Types d'échantillons, Motifs de test, Motifs de rejet |
| Tests personnalisés | Configuration du type de test, Types d'échantillons, Motifs de test, Motifs de rejet, Raisons de l'échec des tests, Symptômes, Unités de résultat du test, Méthodes de test, Catégories de tests |

Les listes qui servent tous les modules se trouvent sous **ADMIN → Listes de
référence** : Divisions géographiques, Partenaires et Sources de financement.
Sur un LIS, le Stockage en laboratoire se trouve sous **ADMIN → Paramètres**.
Une installation autonome n'affiche aucune entrée de menu Stockage en
laboratoire.

Un type d'échantillon ajouté sous Charge virale du VIH n'atteint pas le
formulaire EID. L'ajouter sous chaque test qui en a besoin.

## Ajouter une entrée

**Choisir le type d'installation, puis suivre ses étapes de haut en bas.**

=== "STS ou autonome"

    1. Aller à **ADMIN → Paramètres des tests**, sélectionner le test à
       gauche, puis **Ouvrir** à côté de la liste. Par exemple, sélectionner
       **Charge virale du VIH**, puis **Types d'échantillons**. Pour une liste
       partagée, aller à **ADMIN → Listes de référence** et sélectionner la
       liste.
    2. Sélectionner le bouton d'ajout en haut à droite de la liste. Il porte le
       nom de la liste, par exemple **Ajouter un type d'échantillon VL**.

        ??? info "Bouton d'ajout de chaque liste"

            | Liste | Bouton |
            | --- | --- |
            | Charge virale du VIH | **Ajouter un type d'échantillon VL**, **Ajouter un motif de rejet d'échantillon VL**, **Ajouter le motif du test VL**, **Ajouter un résultat VL**, **Ajouter un régime ART VL**, **Ajouter un motif d'échec du test VL** (sur Raisons de l'échec des tests), **Ajouter les actions correctives recommandées** |
            | EID | **Ajouter un type d'échantillon EID**, **Ajouter un motif de rejet d'échantillon EID**, **Ajouter un motif de test EID**, **Ajouter un résultat EID** |
            | COVID-19 | **Ajouter un type d'échantillon COVID-19**, **Ajouter un motif de rejet d'échantillon COVID-19**, **Ajouter un motif de test COVID-19**, **Ajouter un résultat COVID-19**, **Ajouter un symptôme COVID-19**, **Ajouter une comorbidité COVID-19**, **Ajouter un kit de test QC COVID-19** |
            | Hépatite | **Ajouter un type d'échantillon d'hépatite**, **Ajouter un motif de rejet d'échantillon d'hépatite**, **Ajouter un motif de test d'hépatite**, **Ajouter un résultat d'hépatite**, **Ajouter une comorbidité de l'hépatite**, **Ajouter un facteur de risque de l'hépatite** |
            | Tuberculose | **Ajouter un type d'échantillon de tuberculose**, **Ajouter un motif de rejet d'échantillon TB**, **Ajouter un motif de test TB**, **Ajouter un résultat TB** |
            | CD4 | **Ajouter un type d'échantillon CD4**, **Ajouter un motif de rejet d'échantillon CD4**, **Ajouter un motif de test CD4** |
            | Tests personnalisés | **Ajouter un type d'échantillon**, **Ajouter un motif de test**, **Ajouter la raison de l'échec du test**, **Ajouter un symptôme**, **Ajouter le motif de rejet de l'échantillon**, **Ajouter une unité de résultat**, **Ajouter une méthode de test**, **Ajouter une catégorie de test**, **Ajouter un type de test** |
            | Listes de référence | **Ajouter une division géographique**, **Ajouter un partenaire de mise en œuvre**, **Ajouter une source de financement** |

    3. Saisir le nom de l'entrée, et son code lorsque le formulaire le demande.
    4. Régler le statut sur **Actif**.
    5. Sélectionner **Envoyer**.
    6. Ouvrir le formulaire de demande. L'entrée apparaît dans sa liste
       déroulante.

    ??? info "Ajouter un district"

        Sur **Divisions géographiques**, laisser **Division géographique
        parente** vide lors de l'ajout d'une province. Le régler sur la
        province lors de l'ajout d'un district. Un district sans parent
        n'apparaît sous aucune province sur le formulaire de demande.

    ??? info "Sur une installation autonome"

        Sur une installation autonome, les Divisions géographiques et les
        listes de Tests personnalisés (sauf Configuration du type de
        test) n'ont pas de bouton d'ajout. Elles se tiennent uniquement sur
        le STS.

=== "LIS"

    Un LIS affiche ces listes sans bouton d'ajout. Les listes viennent du STS.

    1. Demander à l'administrateur du STS d'ajouter l'entrée sur le STS.
    2. Une fois l'entrée ajoutée, sélectionner **Forcer la synchronisation à
       distance** en bas à droite de n'importe quelle page du LIS.
    3. Ouvrir le formulaire de demande. L'entrée apparaît dans sa liste
       déroulante.

    ??? info "Le Stockage en laboratoire est tenu par le laboratoire"

        Le Stockage en laboratoire est tenu par le laboratoire : sur le LIS, ou
        sur le STS par un utilisateur de laboratoire d'analyse qui a le rôle
        Admin intégré.
        **ADMIN → Paramètres → Stockage en laboratoire** relève du
        laboratoire. Y sélectionner **Ajouter un congélateur/stockage
        de laboratoire** pour ajouter un congélateur.

## Retirer une entrée

Passer les entrées en inactif au lieu de les supprimer. Une entrée inactive
quitte le formulaire et reste lisible sur les fiches qui l'utilisent déjà.

1. Ouvrir la liste, comme à l'étape 1 de [Ajouter une entrée](#ajouter-une-entree).
2. Sur la ligne de l'entrée, régler le statut sur **Inactif**.
3. Sélectionner **OK** pour confirmer.
4. Ouvrir le formulaire de demande. L'entrée n'est plus proposée.

??? info "Si la ligne n'a pas de liste de statut"

    Sélectionner **Modifier** sur la ligne, régler le statut sur **Inactif**,
    puis sélectionner **Envoyer**. Sur un LIS, le statut ne peut pas être
    modifié. Retirer l'entrée sur le STS. Sur une installation autonome,
    retirer les entrées de Tests personnalisés sur le STS.

??? warning "Renommer ou supprimer une province ou un district"

    Les structures rattachées perdent leur lien, et les filtres de localisation
    de tous les rapports cessent de correspondre. Faire valider la modification
    par l'équipe nationale d'abord.

    Pour fondre une province ou un district en double dans un autre, utiliser
    **Fusionner les divisions géographiques** sur la liste des Divisions
    géographiques. Ce bouton existe uniquement sur le STS.

## Configurer un test personnalisé

Un test personnalisé (Custom Test) est un type de test qui n'est pas l'un des
modules intégrés. Il se définit sous **ADMIN → Paramètres des tests**,
**Tests personnalisés**, sous **Configuration du type de test**.

1. Ajouter au moins une entrée sous **Méthodes de test**. Chaque groupe de
   résultats en demande une. Ajouter les unités sous **Unités de résultat du
   test** si les résultats en portent.
2. Ajouter les types d'échantillons, motifs de test et motifs de rejet dont il
   a besoin, sous les listes correspondantes de Tests personnalisés.
3. Aller à **ADMIN → Paramètres des tests**, sélectionner **Tests
   personnalisés**, puis **Configuration du type de test**.
4. Sélectionner **Ajouter un type de test** et définir le test, ou
   **Importer un type de test** pour charger un test exporté d'une autre
   installation.

### Autoriser les échantillons prélevés hors de toute clinique

Les échantillons Outreach viennent d'une école, d'un village ou d'une campagne.
Ils ont une province et un district, mais pas de clinique. Chaque test
personnalisé les autorise ou non.

1. Sur le STS, ou sur une installation autonome, aller à **ADMIN → Paramètres
   des tests**, sélectionner **Tests personnalisés**, puis **Configuration du
   type de test**.
2. Sélectionner **Modifier** sur le test.
3. Mettre **Allow Outreach samples (no clinic)** sur **Oui**.
4. Enregistrer la page.

InteLIS ajoute une seule structure nommée **Outreach** pour tout le pays. Ne pas
ajouter une structure Outreach par district. Chaque échantillon garde son propre
district. Chaque laboratoire reçoit l'option et la structure à sa prochaine
synchronisation.

??? info "Pour les utilisateurs du STS limités à certaines structures"

    Ajouter **Outreach** aux structures de chaque utilisateur qui enregistre ces
    échantillons. L'utilisateur voit alors les échantillons Outreach de tous les
    districts.

Pour enregistrer un échantillon, voir
[Enregistrer un échantillon Outreach](register-a-request.md#enregistrer-un-echantillon-outreach).

### Enregistrer les résultats d'un analyseur

InteLIS enregistre les résultats d'un analyseur sur un test personnalisé quand
le test indique ce que l'analyseur envoie. L'analyseur doit déjà être
[connecté à InteLIS](../guides/setting-up-interfacing-tool.md).

1. Sous **Configuration du type de test**, modifier le test.
2. Dans le groupe de résultats, saisir le nom que l'analyseur donne au test
   dans **Noms du test sur l'analyseur**. Séparer plusieurs noms par des
   virgules.
3. Sélectionner une seule méthode de test dans ce groupe. Aucun autre groupe ne
   peut avoir la même méthode. Un panel, comme
   HPV 16 et HPV 18/45, demande un groupe de résultats pour chaque résultat.
4. À côté de chaque réponse, saisir ce que l'analyseur envoie pour elle dans
   **Valeurs de l'analyseur**. Par exemple, saisir `POS, DETECTED` à côté de
   Positif. Une valeur identique à la réponse n'est pas à saisir.
5. Pour un nombre, sélectionner chaque unité que l'analyseur envoie sous
   **Unité de résultat du test**. InteLIS ne convertit pas les unités.
6. Sélectionner **Envoyer**.

InteLIS cherche un résultat dont le nom est saisi uniquement parmi les
échantillons de ce test personnalisé. Ne pas saisir le nom d'un test qu'un autre
module, comme la charge virale, enregistre.

Chaque résultat apparaît comme un test sur la page de résultat de
l'échantillon. Le laboratoire le vérifie toujours et saisit l'interprétation
finale.

??? info "Résultats qu'InteLIS laisse au laboratoire"

    InteLIS n'enregistre pas un résultat quand :

    - le test n'indique pas le nom, la valeur ou l'unité de l'analyseur
    - le résultat n'est pas un nombre simple, comme `<20`, dans un groupe
      numérique
    - l'échantillon est rejeté ou verrouillé, ou a déjà une interprétation
      finale
    - deux échantillons du test ont le même code

    Le journal système montre le nom, l'unité ou la valeur à ajouter.
    L'ajouter au test, et le résultat suivant est enregistré. Les résultats
    arrivés plus tôt ne sont pas relus d'eux-mêmes. Les saisir à la main.

## Vérifier que tout fonctionne

| Modification | Contrôle |
| --- | --- |
| Nouvelle entrée | Elle apparaît dans sa liste déroulante sur le formulaire de demande |
| Entrée retirée | Elle quitte le formulaire et reste lisible sur une fiche existante |
| Nouveau district | Il apparaît sous sa province sur le formulaire de demande |
| Nouveau test personnalisé | Il apparaît sur le formulaire de demande des tests personnalisés |
