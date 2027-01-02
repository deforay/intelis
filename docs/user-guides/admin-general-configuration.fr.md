---
description: Référence de chaque paramètre de la page Configuration générale, de son effet et de la façon de vérifier une modification.
audience: [system-admin, lab-admin]
module: [all]
type: reference
reviewed: 2027-01-02
reviewed_against: 5.9.49
---

# Paramètres de la configuration générale

Référence de **ADMIN → Paramètres → Configuration générale**.
Chaque paramètre s'applique aussitôt à tous les utilisateurs de l'installation.

Les paramètres listés sous
[Modifications à faire valider](administer-intelis.md#modifications-a-faire-valider)
demandent d'abord l'accord de l'équipe nationale.

## Modifier un paramètre

1. Aller à **ADMIN → Paramètres → Configuration générale**. La page s'ouvre
   en lecture seule.
2. Sélectionner **Modifier la configuration générale**.
3. Trouver le paramètre avec **Rechercher les paramètres par mot-clé**, ou
   choisir sa section dans la liste à gauche.
4. Modifier le paramètre.
5. Sélectionner **Enregistrer**.
6. Sur le STS, InteLIS peut afficher la liste des modifications qui vont à tous
   les laboratoires. Vérifier la liste, saisir `ALL LABS`, puis sélectionner
   **Modifier tous les laboratoires**. Voir
   [Paramètres envoyés à tous les laboratoires](#parametres-envoyes-a-tous-les-laboratoires).
7. Vérifier l'effet avec la ligne correspondante de
   [Vérifier une modification](#verifier-une-modification).

Sur un LIS en ligne partagé par plusieurs laboratoires, un utilisateur d'un seul
laboratoire peut lire cette page mais ne peut pas l'enregistrer.

## Paramètres envoyés à tous les laboratoires

Le STS envoie certains paramètres à chaque laboratoire à la synchronisation
suivante. Sur le STS, ces paramètres portent **Envoyé à tous les laboratoires**
sous leur nom. Sur un LIS, ils portent **Le STS peut remplacer cette valeur**,
car une modification ultérieure sur le STS écrase la valeur du laboratoire.

Pour ne voir que ces paramètres, cocher **Uniquement les paramètres envoyés à
tous les laboratoires** sur le STS, ou **Uniquement les paramètres que le STS
peut remplacer** sur un LIS.

Les panneaux ci-dessous suivent l'ordre de la page. Les panneaux sous **Général**
s'appliquent à tous les tests. Chaque test a son panneau sous **Tests**, qui
n'apparaît que si l'installation exécute ce test.

## Pays et langue

| Paramètre | Contrôle |
| --- | --- |
| Pays d'installation | La mise en page du formulaire de demande. Chaque pays a son formulaire |
| Fuseau horaire par défaut | Le fuseau horaire porté par chaque fiche |
| Paramètres régionaux du système | La langue de l'interface |
| Format de date | L'affichage des dates dans InteLIS : **DD-MMM-YYYY** (22-Sep-2026) ou **DD-MM-YYYY** (22-09-2026) |
| Email du support | L'adresse qui reçoit les demandes d'assistance. Vide, le lien **Support** est masqué. Les demandes partent par le même serveur de messagerie que les e-mails de résultats, depuis l'adresse de **Modifier la configuration de l'e-mail des résultats du test** |
| Préfixe téléphonique par défaut | L'indicatif téléphonique du pays |
| Longueur maximale du numéro de téléphone | Le plus long numéro accepté par les formulaires, sans le préfixe |

## Utilisateurs et confidentialité

| Paramètre | Contrôle |
| --- | --- |
| Proposer le chiffrement des données du patient | Si les formulaires de demande et de patient proposent de chiffrer le nom et l'identifiant du patient. La question n'apparaît que si le serveur a une **Clé de chiffrement des patients**. Sur certains formulaires nationaux, elle apparaît toujours |
| Clé de chiffrement des patients | Lecture seule. Affiche **Clé enregistrée** avec un identifiant, ou **Pas encore de clé**. Les serveurs qui ont le même identifiant ont la même clé |
| Permettre aux utilisateurs de modifier leur profil | Si les utilisateurs peuvent modifier leurs propres informations |
| Suivre l'utilisation des pages | Si InteLIS enregistre les pages ouvertes par chaque utilisateur. **Oui** par défaut. Alimente la page Utilisation des pages |
| Mode de formation | Marque l'installation comme un entraînement, et affiche une bannière |
| Texte du mode de formation | Le texte de la bannière. Affiché seulement quand le **Mode de formation** est activé |

??? warning "Pays d'installation et Mode de formation"

    Changer le **Pays d'installation** change le formulaire vu par tous les
    utilisateurs. Le nouveau formulaire peut ne pas porter les champs de
    l'ancien.

    Le **Mode de formation** est réservé à une installation d'entraînement. Ne
    jamais l'activer sur une installation qui contient de vraies fiches de
    patients.

    Le **Mode de formation** affiche seulement la bannière, et imprime son texte
    sur certains formulaires de résultats. Il n'empêche pas l'installation de se
    synchroniser avec le STS, d'envoyer les résultats par e-mail ni d'importer
    les résultats des automates. Pour empêcher une installation
    d'entraînement de se synchroniser avec le STS réel, régler son **Type
    d'instance** sur **Mode autonome** dans **System Admin**. Voir
    [Utiliser l'espace System Admin](admin-system-administration.md).

## Échantillons et résultats

| Paramètre | Contrôle |
| --- | --- |
| Autoriser le même utilisateur à réviser et approuver | Si une même personne peut réviser et approuver un résultat |
| Approuver automatiquement les résultats de l'Interface Tool | Si les résultats reçus par l'outil d'interface sont approuvés sans contrôle humain. **Oui** par défaut. Distinct du paramètre API de chaque test |
| Jours d'expiration de l'échantillon | Nombre de jours après le prélèvement avant qu'un échantillon encore sans résultat passe à Expiré. Obligatoire, au moins 90 |
| Jours de verrouillage des échantillons | Nombre de jours après la dernière modification avant qu'un échantillon Accepté ou Rejeté soit verrouillé. Obligatoire, au moins 7 |
| Importer les résultats dont l'ID de l'échantillon est inconnu | Si un import manuel accepte des lignes dont l'ID de l'échantillon est inconnu d'InteLIS |

!!! warning "Les résultats d'interface sont approuvés automatiquement par défaut"

    Avec la valeur par défaut **Oui**, les résultats de l'outil d'interface sont
    acceptés sans revue, même lorsque chaque paramètre d'approbation
    automatique des résultats de l'API est désactivé. Si une personne doit revoir
    ces résultats, régler **Approuver automatiquement les résultats de
    l'Interface Tool** sur **Non**. Vérifier ensuite que le résultat suivant de
    l'automate attend l'approbation et n'est pas Accepté.

## Impression et exportation

| Paramètre | Contrôle |
| --- | --- |
| En-tête | Le titre imprimé sur les rapports |
| Image du logo | Le logo imprimé sur les rapports |
| Format du nom du patient | **Prénom + Nom**, **Nom complet** ou **Cacher le nom du patient** |
| Afficher l'émoticône/l'émoticône | Si les PDF de résultats portent un smiley. Seuls certains formulaires nationaux l'utilisent |
| Mise en page PDF par lots | **Standard** ou **Compact** |
| Format du code-barres | `C39`, `C39+`, `C128` ou `QRCODE` |
| Impression d'étiquettes code-barres des échantillons | **Désactivé**, **Imprimante Zebra** ou **Dymo LabelWriter 450**. Zebra et Dymo ajoutent une zone obligatoire **Format des étiquettes Zebra** ou **Format des étiquettes DYMO** contenant le modèle d'étiquette |
| Séparateur CSV, CSV Enveloppe | Le séparateur et les guillemets des fichiers CSV exportés |
| Modèles de type de test | Un modèle PDF par type de test, avec sa **Marge de l'en-tête**, pour les rapports de résultats |

Régler **Format du nom du patient** sur **Cacher le nom du patient** lorsque les
PDF de résultats passent par un circuit qui ne doit pas porter de noms de
patients.

## Connexions

| Paramètre | Contrôle |
| --- | --- |
| Connexion au STS | Lecture seule, affiché seulement sur un LIS. **Connecté** signifie que le laboratoire a un jeton que le STS accepte. Vérifiez l'heure de la dernière synchronisation à côté. **Non connecté** signifie que le laboratoire ne peut pas se synchroniser avant de recevoir une clé de configuration de l'administrateur STS |
| Synchroniser les demandes des derniers (jours) | La période dans laquelle chaque synchronisation cherche les demandes modifiées |
| Les laboratoires acceptent les commandes du STS | Si un laboratoire exécute les commandes envoyées par le STS |
| Les laboratoires acceptent les mises à jour lancées depuis le STS | Si le STS peut lancer une mise à jour d'InteLIS dans un laboratoire |
| Limiter les utilisateurs de l'API à leurs propres structures | Si l'API refuse les échantillons des structures qui ne sont pas rattachées à l'utilisateur. Affiché seulement sur le STS |
| Renouveler les jetons API après (jours) | L'âge auquel un jeton API est remplacé. `0` signifie jamais |
| Autoriser les connexions de l'Interface Tool | Si l'API de l'outil d'interface est ouverte, et si le panneau **Connexions des outils d'interface** apparaît sur les laboratoires d'analyse. **Non** par défaut |
| Afficher la page Tablettes | Si le menu affiche **Admin → Surveillance → Tablettes**. **Automatique : dès qu'une tablette s'est connectée** est la valeur par défaut. **Oui** l'affiche toujours. **Non** la masque toujours |
| Connexion au tableau de bord national | Lecture seule. **Désactivé** signifie qu'il n'y a pas d'URL, donc InteLIS n'envoie rien. **Connecté** signifie qu'InteLIS envoie des données au tableau de bord (Smart Connect). **Pas encore connecté** signifie qu'InteLIS réessaie à chaque synchronisation. Pour désactiver la connexion, supprimez l'URL. La clé reste enregistrée |
| URL du tableau de bord national | L'adresse de Smart Connect. InteLIS vérifie une nouvelle URL quand vous quittez le champ, et ne l'enregistre que si Smart Connect y répond |
| Clé du tableau de bord national | La clé qui connecte ce serveur au tableau de bord national (Smart Connect). Affiche **Clé enregistrée** avec les derniers caractères de la clé, ou **Pas encore de clé**. Dans un laboratoire, elle est en lecture seule, car elle vient du STS. Voir [Ajouter ou remplacer la clé du tableau de bord national](#ajouter-ou-remplacer-la-clé-du-tableau-de-bord-national) |

## Ajouter ou remplacer la clé du tableau de bord national

Faites-le sur le STS. Un serveur sans STS a sa propre clé.

1. Demandez la clé à l'administrateur du tableau de bord national.
2. Sélectionnez **Modifier la configuration générale** et allez à **Connexions**.
3. Vérifiez que **URL du tableau de bord national** est correcte.
4. Sélectionnez **Ajouter une clé** ou **Remplacer la clé**, et collez la clé.
5. Quittez le champ. InteLIS vérifie la clé auprès du tableau de bord et affiche
   le résultat sous le champ. Une clé correcte connecte ce serveur aussitôt.
6. Sélectionnez **Enregistrer**. Sur le STS, confirmez la modification pour tous
   les laboratoires.

InteLIS enregistre seulement une clé que le tableau de bord accepte. Les
laboratoires déjà connectés au tableau de bord restent connectés.

## Panneaux des tests

Chaque test a son panneau : **Réglages de la charge virale**, **Paramètres EID**,
**Paramètres CD4**, **Réglages TB**, **Paramètres de l'hépatite**, **Paramètres
Covid-19** et **Paramètres des tests personnalisés**. Une
modification dans un panneau n'atteint pas les autres.

| Paramètre | Contrôle | Panneaux |
| --- | --- | --- |
| Format de l'ID de l'échantillon | La construction des ID d'échantillon de ce module. Voir [Formats d'ID d'échantillon](#formats-did-dechantillon) | Tous |
| Longueur minimale de l'identifiant du patient | Le plus court identifiant de patient accepté par le formulaire | Tous |
| Demande de copie sur les formulaires Enregistrer et Suivant | Si **Enregistrer et suivant** reporte les valeurs de la demande précédente | Charge virale, EID, Covid-19. Seuls certains formulaires nationaux l'utilisent |
| Approbation automatique des résultats API VL, Approbation automatique des résultats API EID, Approbation automatique des résultats API COVID-19, Approbation automatique des résultats de l'API TB | Si les résultats reçus par l'API sont approuvés sans contrôle humain | Charge virale, EID, Covid-19, TB |
| Afficher le nom du participant dans le manifeste VL / EID / COVID-19 / TB / CD4, Afficher le nom du participant dans le manifeste hépatite, Afficher le nom du participant dans le manifeste des tests de laboratoire personnalisés | Si le nom du participant s'imprime sur le manifeste de ce module | Tous |
| Tests de confirmation positifs Covid-19 requis | Si un résultat COVID-19 positif demande un test de confirmation | Covid-19 |
| Afficher le tableau des tests dans le PDF des résultats | Si le PDF de résultats liste chaque test réalisé | Covid-19, Tests personnalisés |

Les **Réglages de la charge virale** portent en plus :

| Paramètre | Contrôle |
| --- | --- |
| Limite du seuil de charge virale | La valeur à partir de laquelle un résultat est élevé |
| VL Objectif mensuel | **Activer** ou **Désactiver**. Activé, le tableau de bord montre le travail de chaque laboratoire face à ses objectifs. Les objectifs eux-mêmes se règlent par laboratoire d'analyse, sous [Configurer un laboratoire d'analyse](admin-facilities.md#configurer-un-laboratoire-danalyse) |
| Interpréter et convertir les résultats de la LV | Si InteLIS convertit et interprète les valeurs de charge virale importées |
| Afficher le résultat du journal VL | Si la valeur logarithmique s'imprime à côté des copies par millilitre |
| Message sur la charge virale élevée | Le message imprimé sur un résultat égal ou supérieur au seuil |
| Message de faible charge virale | Le message imprimé sur un résultat inférieur au seuil |
| Format d'exportation de la charge virale | **Format par défaut** ou **Format CRESAR**. Seuls certains formulaires nationaux l'utilisent |

Les **Réglages TB** portent en plus :

| Paramètre | Par défaut | Contrôle |
| --- | --- | --- |
| Enregistrer un pool GeneXpert négatif sur chacun de ses échantillons | **Non** | Si un résultat de pool GeneXpert négatif est enregistré comme **MTB not detected** sur chaque échantillon du pool. Le régler sur **Oui** uniquement si le programme national accepte les tests en pool pour la validation des résultats. Un pool non négatif n'est jamais enregistré. Le régler sur le STS, qui l'envoie à chaque laboratoire. Voir [Tester des échantillons TB groupés sur GeneXpert](test-pooled-tb-samples.md) |

??? warning "Approbation automatique des résultats de l'API"

    Les résultats reçus par l'API sont diffusés sans contrôle humain. C'est sûr
    lorsque l'automate est fiable et que le circuit des lots est respecté. Ce
    n'est pas sûr lorsque les ID d'échantillon sont saisis à la main sur
    l'automate.

## Formats d'ID d'échantillon

Chaque module a son format et son préfixe. La page montre un exemple des prochains
ID sous le format. Le numéro courant compte au moins
quatre chiffres et repart à zéro chaque année.

| Format | Construit | Exemple avec le préfixe `VL` |
| --- | --- | --- |
| Année | Préfixe, année sur 2 chiffres, numéro | `VL260001` |
| Mois et année | Préfixe, mois, année sur 2 chiffres, numéro | `VL08260001` |
| Code de la province et date | Code de province, date au format AAMMJJ, numéro | `122608190001` |
| Année et code de la province | Année sur 2 chiffres, code de province, préfixe, numéro. Seuls certains formulaires nationaux l'utilisent | `2612VL0001` |
| Numérique, Alphanumérique | Préfixe, numéro. Sans date | `VL0001` |

Les échantillons enregistrés sur le STS portent un `R` initial. Sur certains
formulaires de pays, chaque ID d'échantillon porte un `R` initial
supplémentaire. Lorsqu'un code
de laboratoire est ajouté, un trait d'union le sépare du numéro courant, comme
dans `VL0826-NMC-0019`.

Un nouveau format ou préfixe s'applique aux échantillons enregistrés à partir de
ce moment. Les échantillons existants gardent l'ancien : le laboratoire a alors
deux schémas en même temps.

## Vérifier une modification

| Modification | Contrôle |
| --- | --- |
| Format de date, En-tête, Image du logo | Ouvrir un rapport et le lire |
| Format de l'ID de l'échantillon | Enregistrer une demande et lire l'ID de l'échantillon attribué |
| Format du code-barres | Imprimer un PDF de lot et scanner un code-barres |
| Autoriser le même utilisateur à réviser et approuver | Réviser un résultat, puis tenter d'approuver ce même résultat |
| Approbation automatique des résultats de l'API | Envoyer un résultat par l'API et lire son statut |
| VL Objectif mensuel | Ouvrir le tableau de bord et trouver les graphiques d'objectifs |
| Paramètres PDF des résultats | Imprimer un PDF de résultats |
| Jours de verrouillage des échantillons | Ouvrir un échantillon Accepté ou Rejeté non modifié depuis plus longtemps que la limite et tenter de le modifier |
