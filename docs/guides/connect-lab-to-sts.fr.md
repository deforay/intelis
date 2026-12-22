---
description: Obtenir une clé de configuration sur le STS, la saisir sur la machine du laboratoire, puis vérifier la synchronisation.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-22
reviewed_against: 5.9.29
---
# Connecter un laboratoire au STS

L'InteLIS d'un laboratoire envoie les résultats au STS et en reçoit les
demandes. Pour connecter un laboratoire, faire trois choses dans cet ordre :

| Partie | Où | Ce qui se passe |
| --- | --- | --- |
| 1. Obtenir une clé de configuration | Sur le STS, dans un navigateur | L'administrateur du STS crée une clé à usage unique pour le laboratoire. |
| 2. Saisir la clé | Sur la machine du laboratoire | Le laboratoire saisit l'adresse du STS et la clé. |
| 3. Vérifier la connexion | Sur les deux | Le laboratoire se synchronise, et le STS affiche sa ligne en vert. |

**Obtenir la clé de configuration avant de commencer sur la machine du
laboratoire.** Le laboratoire ne peut pas se connecter sans elle.

Les images montrent les écrans en anglais.

**Choisir la situation qui correspond, puis suivre ses étapes de haut en bas.**

=== "Nouvelle machine du laboratoire"

    Utiliser cette situation quand InteLIS est en cours d'installation sur la
    machine du laboratoire, ou que le navigateur affiche encore la page
    **Database Setup**.

    ### Partie 1 : obtenir une clé de configuration sur le STS

    L'administrateur du STS fait cette partie. Un laboratoire sans accès au
    STS lui demande la clé, puis commence à la partie 2.

    1. Ouvrir le STS dans un navigateur, par exemple
       `https://sts.example.org`, et se connecter comme administrateur.
    2. Aller à **ADMIN → Structures sanitaires**. Trouver le laboratoire, puis
       sélectionner **Modifier** sur sa ligne.

        ![La page des structures sur le STS. Le bouton Modifier (Edit) de la ligne du laboratoire est encadré.](../assets/images/setup/sts-facilities.png)

        ??? failure "Si le laboratoire n'est pas dans la liste"

            Sélectionner **Ajouter une structure** et l'ajouter, avec **Type
            de structure** réglé sur **Laboratoire d'analyse**. Voir
            [Ajouter une structure](../user-guides/admin-facilities.md#ajouter-une-structure).
            Puis sélectionner **Modifier** sur sa ligne.

    3. Trouver le cadre **Setup Key** (clé de configuration) sur la page du
       laboratoire. Sélectionner **Create Setup Key** (créer une clé de
       configuration).

        ![Le cadre Setup Key sur la page du laboratoire. Le bouton Create Setup Key est encadré.](../assets/images/setup/sts-setup-key-create.png)

        ??? failure "S'il n'y a pas de cadre **Setup Key**"

            - Le cadre apparaît seulement sur le STS, jamais sur la machine
              d'un laboratoire.
            - Le compte doit avoir le rôle d'administrateur.
            - **Type de structure** doit être **Laboratoire d'analyse**.
            - Un STS d'une version plus ancienne n'a pas de clés de
              configuration. Mettre à jour le STS.

    4. Copier la clé à 16 chiffres, et la noter avec l'adresse du STS. **La
       clé ne s'affiche qu'une seule fois.**

        ![La nouvelle clé de configuration, 4821-0937-5562-1048, avec un bouton Copy (copier) à côté.](../assets/images/setup/sts-setup-key-shown.png)

    5. Donner la clé et l'adresse du STS à la personne qui configure le
       laboratoire. Ne pas publier la clé dans une discussion de groupe.

        ??? info "Combien de temps fonctionne une clé de configuration"

            Une clé fonctionne une seule fois, pendant 7 jours, et seulement
            pour le laboratoire pour lequel elle a été créée. Créer une
            nouvelle clé arrête la précédente. Pour arrêter une clé devenue
            inutile, sélectionner **Cancel Key** (annuler la clé).

    ### Partie 2 : saisir la clé sur la machine du laboratoire

    6. Si InteLIS n'est pas encore installé, l'installer d'abord. Suivre
       [Installer InteLIS sur Ubuntu](installing-intelis-on-ubuntu.md) jusqu'à
       **Configurer dans le navigateur**, puis revenir ici. Quand le programme
       d'installation demande **STS address**, saisir l'adresse de l'étape 5.
    7. Sur la machine du laboratoire, ouvrir <http://intelis/> dans un
       navigateur. La page **Database Setup** (configuration de la base de
       données) s'ouvre, déjà remplie. Le champ du mot de passe affiche `********`, car le mot de
       passe est déjà enregistré. Le laisser tel quel. Sélectionner
       **Next** (suivant).

        ![La page Database Setup. Le bouton Next est encadré.](../assets/images/setup/lab-database-setup.png)

    8. Sur **Instance Setup** (configuration de l'instance), garder **LIS with
       Remote Ordering Enabled**. Vérifier que la case en dessous affiche
       l'adresse du STS. Si elle est vide, saisir l'adresse.
    9. Saisir la clé de configuration dans la case suivante, puis sélectionner
       **Connect** (connecter). Les tirets sont facultatifs.

        ![La page Instance Setup avec l'adresse du STS et la clé de configuration saisies. La clé et le bouton Connect sont encadrés.](../assets/images/setup/lab-instance-setup.png)

    10. Attendre. Le laboratoire télécharge ses listes depuis le STS, ce qui
        peut durer plusieurs minutes. La page affiche ensuite
        `Connected to the STS as lab:`. **Vérifier que le nom du laboratoire
        est le bon.**

        ![La page affiche Connected to the STS as lab: Central Reference Laboratory.](../assets/images/setup/lab-connected.png)

        ??? failure "S'il indique `This setup key is wrong, used or expired`"

            Vérifier que la clé ne contient pas de faute de frappe, puis la
            saisir de nouveau. Si elle échoue toujours, créer une nouvelle clé
            comme dans la partie 1.

        ??? failure "S'il indique `Could not connect to the STS`"

            Ouvrir l'adresse du STS dans un nouvel onglet du navigateur sur
            cette machine. Si la page de connexion du STS ne s'ouvre pas,
            vérifier l'adresse, la connexion internet et le VPN.

        ??? note "Si la page affiche une liste de laboratoires au lieu de la clé"

            Le STS utilise une version plus ancienne, sans clés de
            configuration. Choisir dans la liste le laboratoire que sert cette
            machine.

        ??? failure "Si le nom d'un autre laboratoire s'affiche"

            La clé a été créée pour un autre laboratoire. Terminer la
            configuration, puis suivre la situation **Mauvais STS ou mauvais
            laboratoire**.

    11. Choisir les tests, le pays, le fuseau horaire et la langue.
        Sélectionner **Next**.
    12. Renseigner le premier administrateur du laboratoire, puis sélectionner
        **Finish** (terminer). La page de connexion s'ouvre.

        ![La page Admin Setup. Le bouton Finish est encadré.](../assets/images/setup/lab-admin-setup.png)

    ### Partie 3 : vérifier la connexion

    13. Sur la machine du laboratoire, ouvrir un terminal et lancer tout de
        suite une synchronisation, au lieu d'attendre celle qui est planifiée :

        ```bash
        sudo intelis sync-sts
        ```

        Si une étape affiche une erreur, voir
        [Résultats qui n'atteignent pas le STS](sts-sync-not-working.md).

    14. Sur le STS, aller à **ADMIN → Surveillance → État de la
        synchronisation du laboratoire**. La ligne du laboratoire est
        verte, et sa dernière synchronisation date de quelques minutes.

        ![La page État de la synchronisation du laboratoire sur le STS, avec la dernière synchronisation du laboratoire.](../assets/images/setup/sts-lab-sync-status.png)

    Le laboratoire est connecté. Il se synchronise désormais seul toutes les
    5 minutes.

=== "InteLIS déjà utilisé"

    Utiliser cette situation quand on se connecte déjà à InteLIS sur la
    machine du laboratoire, mais qu'elle n'est pas connectée au STS ou que sa
    connexion ne fonctionne plus.

    ### Partie 1 : obtenir une clé de configuration sur le STS

    L'administrateur du STS fait cette partie. Un laboratoire sans accès au
    STS lui demande la clé, puis commence à la partie 2.

    1. Ouvrir le STS dans un navigateur, par exemple
       `https://sts.example.org`, et se connecter comme administrateur.
    2. Aller à **ADMIN → Structures sanitaires**. Trouver le laboratoire, puis
       sélectionner **Modifier** sur sa ligne.

        ![La page des structures sur le STS. Le bouton Modifier (Edit) de la ligne du laboratoire est encadré.](../assets/images/setup/sts-facilities.png)

        ??? failure "Si le laboratoire n'est pas dans la liste"

            Sélectionner **Ajouter une structure** et l'ajouter, avec **Type
            de structure** réglé sur **Laboratoire d'analyse**. Voir
            [Ajouter une structure](../user-guides/admin-facilities.md#ajouter-une-structure).
            Puis sélectionner **Modifier** sur sa ligne.

    3. Trouver le cadre **Setup Key** (clé de configuration) sur la page du
       laboratoire. Sélectionner **Create Setup Key** (créer une clé de
       configuration).

        ![Le cadre Setup Key sur la page du laboratoire. Le bouton Create Setup Key est encadré.](../assets/images/setup/sts-setup-key-create.png)

        ??? failure "S'il n'y a pas de cadre **Setup Key**"

            - Le cadre apparaît seulement sur le STS, jamais sur la machine
              d'un laboratoire.
            - Le compte doit avoir le rôle d'administrateur.
            - **Type de structure** doit être **Laboratoire d'analyse**.
            - Un STS d'une version plus ancienne n'a pas de clés de
              configuration. Mettre à jour le STS.

    4. Copier la clé à 16 chiffres, et la noter avec l'adresse du STS. **La
       clé ne s'affiche qu'une seule fois.**

        ![La nouvelle clé de configuration, 4821-0937-5562-1048, avec un bouton Copy (copier) à côté.](../assets/images/setup/sts-setup-key-shown.png)

    5. Donner la clé et l'adresse du STS à la personne qui configure le
       laboratoire. Ne pas publier la clé dans une discussion de groupe.

        ??? info "Combien de temps fonctionne une clé de configuration"

            Une clé fonctionne une seule fois, pendant 7 jours, et seulement
            pour le laboratoire pour lequel elle a été créée. Créer une
            nouvelle clé arrête la précédente. Pour arrêter une clé devenue
            inutile, sélectionner **Cancel Key** (annuler la clé).

    ### Partie 2 : saisir la clé sur la machine du laboratoire

    6. Sur la machine du laboratoire, ouvrir un terminal et exécuter :

        ```bash
        sudo intelis sts-setup
        ```

        Cet enregistrement montre toute la partie 2 :

        [Connexion d'un laboratoire avec une clé de configuration, de `sudo intelis sts-setup` à `STS setup complete!` et au premier jeton STS. Le STS de l'enregistrement est un serveur de test à `https://sts.example.org` avec un seul laboratoire.](../assets/casts/sts-setup.cast){ .asciicast }

    7. À `Enter STS URL (or press Enter to skip)`, saisir l'adresse du STS. Si
       la configuration affiche plutôt `Current STS URL`, vérifier l'adresse
       et appuyer sur Entrée.

        ??? failure "S'il affiche `Cannot connect to STS at this URL`"

            La configuration essaie d'abord `https://`, puis `http://`. Aucun
            des deux n'a atteint le STS.

            - Vérifier que l'adresse ne contient pas de faute de frappe.
            - Ouvrir l'adresse dans un navigateur sur cette machine. Si elle
              ne s'affiche pas, la machine n'a pas d'accès au STS. Vérifier la
              connexion internet ou le VPN.
            - Saisir de nouveau l'adresse. La configuration autorise cinq
              tentatives.

        ??? warning "S'il avertit `This STS URL uses plain HTTP`"

            Le jeton et chaque résultat synchronisé circulent sans
            chiffrement. Utiliser l'adresse `https://` dès que le STS dispose
            d'un certificat, et refaire ces étapes.

    8. À `Setup key (or press Enter to stop)`, saisir la clé de
       configuration. Les tirets sont facultatifs. Le résultat attendu :

        ```text
        [OK] Connected to the STS as lab: <nom du laboratoire> (ID <numéro>)
        ```

        **Vérifier que le nom du laboratoire est le bon.**

        ??? failure "S'il avertit `This setup key is wrong, used or expired`"

            Vérifier que la clé ne contient pas de faute de frappe, puis la
            saisir de nouveau. La configuration autorise cinq tentatives. Si
            la clé échoue toujours, en créer une nouvelle comme dans la
            partie 1.

        ??? note "S'il affiche `This STS does not use setup keys yet`"

            Le STS utilise une version plus ancienne. La configuration
            affiche donc ce message au lieu de demander une clé. Elle demande
            le laboratoire après le téléchargement de l'étape 9. À **Select
            lab** (sélectionner le laboratoire), saisir une partie du nom du
            laboratoire, puis appuyer sur Entrée sur le bon.

    9. Attendre `STS setup complete!`. La configuration télécharge d'abord les
       structures, les laboratoires et les listes. Cela peut durer plusieurs
       minutes sans rien afficher.

    ### Partie 3 : vérifier la connexion

    10. Sur la machine du laboratoire, ouvrir un terminal et lancer tout de
        suite une synchronisation, au lieu d'attendre celle qui est planifiée :

        ```bash
        sudo intelis sync-sts
        ```

        Si une étape affiche une erreur, voir
        [Résultats qui n'atteignent pas le STS](sts-sync-not-working.md).

    11. Sur le STS, aller à **ADMIN → Surveillance → État de la
        synchronisation du laboratoire**. La ligne du laboratoire est
        verte, et sa dernière synchronisation date de quelques minutes.

        ![La page État de la synchronisation du laboratoire sur le STS, avec la dernière synchronisation du laboratoire.](../assets/images/setup/sts-lab-sync-status.png)

    Le laboratoire est connecté. Il se synchronise désormais seul toutes les
    5 minutes.

=== "Mauvais STS ou mauvais laboratoire"

    Utiliser cette situation quand l'adresse du STS a changé, ou que la
    machine est réglée sur le mauvais laboratoire.

    1. Exécuter :

        ```bash
        sudo intelis sts-setup
        ```

    2. La configuration affiche `Current STS URL`. À
       `Is this STS URL correct?` :
        - Pour la garder, appuyer sur Entrée.
        - Pour la changer, répondre **no** (non), puis saisir la nouvelle
          adresse.
    3. La configuration affiche le laboratoire auquel cette machine est
       connectée. À `Is this the correct lab?` :
        - Pour le garder, appuyer sur Entrée. La configuration télécharge les
          dernières listes depuis le STS.
        - Pour le changer, répondre **no**. Saisir une clé de configuration
          créée pour le bon laboratoire. Pour en créer une, suivre la partie 1
          de **InteLIS déjà utilisé**.

        !!! warning "Changer le laboratoire seulement pour corriger une erreur"

            Les résultats et les demandes suivent le laboratoire réglé ici. Le
            changer seulement quand la machine a été réglée sur le mauvais
            laboratoire.

    4. Vérifier que la configuration affiche `STS setup complete!`.
    5. Lancer une synchronisation. Utiliser la situation **Vérifier la
       connexion**.

=== "Vérifier la connexion"

    Utiliser cette situation après la configuration, ou pour confirmer qu'un
    laboratoire est toujours connecté.

    1. Lancer tout de suite une synchronisation complète, au lieu d'attendre
       la synchronisation planifiée :

        ```bash
        sudo intelis sync-sts
        ```

        Elle renouvelle le jeton, puis échange les listes, les résultats, les
        demandes et les commandes à distance avec le STS.

    2. Lire la sortie à la recherche d'erreurs. Si une étape échoue, voir
       [Résultats qui n'atteignent pas le STS](sts-sync-not-working.md).

## Quand la configuration s'arrête tôt

??? failure "`STS setup can only be run for LIS instances.`"

    La machine n'est pas configurée comme laboratoire. Son type d'instance est
    **Mode autonome** ou **STS**. Pour le changer, voir l'avertissement
    **Type d'instance** dans
    [Utiliser l'espace System Admin](../user-guides/admin-system-administration.md).
    Un laboratoire en mode autonome n'a pas de STS. Il n'a donc besoin
    d'aucune connexion.

??? failure "`No STS URL configured; skipping metadata refresh`"

    L'adresse du STS a été sautée. Refaire les étapes avec l'adresse sous la
    main.

??? failure "`Metadata refresh failed`"

    Le STS a répondu à la vérification de l'adresse mais a échoué pendant le
    téléchargement. Relancer le téléchargement seul pour voir l'erreur :

    ```bash
    sudo intelis metadata-sync
    ```

    Puis exécuter de nouveau `sudo intelis sts-setup`.

??? failure "`The STS refused this lab's token`"

    Le STS n'accepte plus le jeton que détient cette machine, par exemple
    après une restauration à partir d'une ancienne sauvegarde. Le laboratoire
    ne peut pas se synchroniser tant qu'il ne s'est pas reconnecté. Suivre
    **InteLIS déjà utilisé** à partir de l'étape 1.

??? failure "`intelis` n'est pas reconnu"

    L'installation est plus ancienne.
    [Mettre à jour InteLIS](updating-intelis-on-ubuntu.md), puis refaire les
    étapes.
