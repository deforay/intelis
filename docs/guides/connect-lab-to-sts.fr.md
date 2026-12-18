---
description: Connecter l'InteLIS d'un laboratoire au STS, ou réparer la connexion, avec sudo intelis sts-setup.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-18
reviewed_against: 5.9.22
---
# Connecter un laboratoire au STS

L'InteLIS d'un laboratoire envoie les résultats au STS et en reçoit les
demandes. Les deux exigent trois éléments : l'adresse du STS, le laboratoire
que sert cette machine, et un jeton STS. Une clé de configuration fournie par
l'administrateur du STS donne le laboratoire et le jeton en une seule étape.
Une seule commande les règle ou les répare tous les trois :

```bash
sudo intelis sts-setup
```

L'exécuter sur la machine InteLIS du laboratoire, jamais sur le STS lui-même.

**Choisir la situation qui correspond, puis suivre ses étapes de haut en bas.**

=== "Première connexion"

    Utiliser cette situation quand le laboratoire n'a jamais été connecté au
    STS, a été installé avec l'adresse du STS laissée vide, ou fonctionne sur
    une machine neuve ou réinstallée.

    1. Obtenir l'adresse du STS auprès du programme national, par exemple
       `https://sts.example.org`.
    2. Demander à l'administrateur du STS une clé de configuration pour le
       laboratoire. Une clé de configuration compte 16 chiffres, par exemple
       `4821-0937-5562-1048`. Elle fonctionne une seule fois, pendant 7 jours.

        ??? info "Pour l'administrateur du STS : créer la clé de configuration"

            1. Sur le STS, ouvrir la page de modification du laboratoire.
            2. Dans le cadre **Setup Key** (clé de configuration),
               sélectionner **Create Setup Key** (créer une clé de
               configuration).
            3. Donner la clé au laboratoire.

            La clé ne s'affiche qu'une seule fois. Une nouvelle clé remplace
            la précédente. Pour arrêter une clé, sélectionner **Cancel Key**
            (annuler la clé).

    3. Ouvrir un terminal sur la machine InteLIS et exécuter :

        ```bash
        sudo intelis sts-setup
        ```

    4. À `Enter STS URL (or press Enter to skip)`, saisir l'adresse du STS.
       La configuration vérifie que le STS répond avant d'enregistrer
       l'adresse.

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

    5. À `Setup key (or press Enter to stop)`, saisir la clé de
       configuration. Les tirets sont facultatifs. Le résultat attendu :

        ```text
        [OK] Connected to the STS as lab: <nom du laboratoire> (ID <numéro>)
        ```

        ??? failure "S'il avertit `This setup key is wrong, used or expired`"

            Vérifier que la clé ne contient pas de faute de frappe, puis la
            saisir de nouveau. La configuration autorise cinq tentatives. Si
            la clé échoue toujours, demander une nouvelle clé à
            l'administrateur du STS.

        ??? note "S'il affiche `This STS does not use setup keys yet`"

            Le STS utilise une version plus ancienne. La configuration
            affiche donc ce message au lieu de demander une clé. Elle demande
            le laboratoire après le téléchargement de l'étape 6. À **Select lab** (sélectionner le
            laboratoire), saisir une partie du nom du laboratoire, puis
            appuyer sur Entrée sur le bon.

    6. Attendre `Refreshing Database Metadata`. La configuration télécharge
       les structures, les laboratoires et les listes depuis le STS. Le
       premier téléchargement peut durer plusieurs minutes sans rien
       afficher.
    7. Vérifier que la configuration affiche cette ligne. Un vidage du cache
       et le premier jeton STS la suivent.

        ```text
        [OK] STS setup complete!
        ```

        [Connexion d'un laboratoire avec une clé de configuration, de `sudo intelis sts-setup` à `STS setup complete!` et au premier jeton STS. Le STS de l'enregistrement est un serveur de test à `https://sts.example.org` avec un seul laboratoire.](../assets/casts/sts-setup.cast){ .asciicast }

    8. Lancer la première synchronisation. Utiliser la situation **Vérifier la
       connexion**.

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
        - Pour le changer, répondre **no**. Demander à l'administrateur du STS
          une clé de configuration pour le bon laboratoire, puis la saisir
          comme dans **Première connexion**, étape 5.

        !!! warning "Changer le laboratoire seulement pour corriger une erreur"

            Les résultats et les demandes suivent le laboratoire réglé ici. Le
            changer seulement quand la machine a été réglée sur le mauvais
            laboratoire.

    4. Vérifier que la dernière ligne contient `STS setup complete!`.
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
    ne peut pas se synchroniser tant qu'il ne s'est pas reconnecté. Demander
    une clé de configuration à l'administrateur du STS, puis suivre
    **Première connexion** à partir de l'étape 3.

??? failure "`intelis` n'est pas reconnu"

    L'installation est plus ancienne.
    [Mettre à jour InteLIS](updating-intelis-on-ubuntu.md), puis refaire les
    étapes.
