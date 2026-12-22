---
description: Installer InteLIS sur une nouvelle machine Ubuntu LTS comme machine du laboratoire ou comme serveur central STS.
audience: [system-admin]
module: [all]
type: how-to
platform: ubuntu
reviewed: 2026-12-22
reviewed_against: 5.9.29
---
# Installer InteLIS sur Ubuntu 24.04 ou ultérieur (Ubuntu LTS uniquement)

Installer InteLIS sur une nouvelle machine Ubuntu, comme machine du
laboratoire ou comme serveur central.

La machine doit exécuter **Ubuntu 24.04 LTS ou une version LTS ultérieure** et
être connectée à internet. Utiliser Ubuntu 26.04 LTS pour une nouvelle
machine. Le compte utilisé a besoin des droits `sudo`.

InteLIS exige **PHP 8.4 (8.4.27 ou plus récent) ou PHP 8.5 (8.5.12 ou plus récent)**. PHP 8.2, 8.3 et les versions plus
anciennes ne sont pas pris en charge. Le programme d'installation choisit
PHP 8.5. Pour installer PHP 8.4 à la place, lancer le programme d'installation
avec `--php=8.4`. Le paquet PHP 8.5
d'Ubuntu 26.04 est aussi accepté, même avec un numéro plus bas, car il contient
le correctif de sécurité. `intelis check` l'indique sur sa ligne `PHP version`.

Pour déplacer un laboratoire existant vers une nouvelle machine avec ses
données, suivre plutôt
[Migrer d'une machine Ubuntu à une autre](migrating-ubuntu-machines.md).

**Choisir la situation qui correspond, puis suivre ses étapes de haut en bas.**

=== "Machine du laboratoire (LIS)"

    ### Avant de commencer : obtenir la clé de configuration sur le STS

    Si le laboratoire n'a pas de STS, passer directement à **Installer**.

    Un laboratoire se connecte à son STS avec une clé de configuration à usage
    unique. Obtenir la clé et l'adresse du STS **avant** l'installation.

    - L'administrateur du STS crée la clé : se connecter au STS, aller à
      **ADMIN → Structures sanitaires**, sélectionner **Modifier** sur le
      laboratoire, puis sélectionner **Create Setup Key** (créer une clé de
      configuration).
      [Connecter un laboratoire au STS](connect-lab-to-sts.md#nouvelle-machine-du-laboratoire)
      montre chaque écran.
    - Toute autre personne demande les deux à l'administrateur du STS.

    ![La nouvelle clé de configuration sur la page du laboratoire, sur le STS.](../assets/images/setup/sts-setup-key-shown.png)

    La clé fonctionne une seule fois, pendant 7 jours.

    ### Installer

    Cet enregistrement montre l'installation, de la première commande à la
    fin. Les longues attentes sont raccourcies.

    [Installation d'une machine du laboratoire, du téléchargement de `setup.sh` à `Setup is complete.` Le STS de l'enregistrement est un serveur de test à `https://sts.example.org`.](../assets/casts/setup-lab.cast){ .asciicast }

    1. Ouvrir un terminal et télécharger le programme d'installation :

        ```bash
        cd ~ && wget -O setup.sh "https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=$(date +%s)"
        ```

    2. Lancer le programme d'installation :

        ```bash
        sudo bash setup.sh
        ```

        ??? failure "S'il s'arrête avec `This script requires an Ubuntu LTS release` ou `requires Ubuntu 22.04 or newer`"

            La machine exécute une version d'Ubuntu non LTS ou trop ancienne.
            Réinstaller la machine avec Ubuntu 26.04 LTS, ou 24.04 LTS, puis
            recommencer à l'étape 1.

    3. Répondre aux questions du programme d'installation :

        | Question | Réponse |
        | --- | --- |
        | Installation folder | Appuyer sur Entrée. |
        | What is this machine? | **Lab machine (LIS)** (machine du laboratoire). |
        | STS address | L'adresse du STS, par exemple `https://sts.example.org`. La demander au programme national. Laisser vide si le laboratoire n'a pas de STS. |
        | New MySQL root password | Un nouveau mot de passe pour cette machine, saisi deux fois. Le noter. |
        | Is this correct? | Vérifier le récapitulatif, puis appuyer sur Entrée (Yes). |

        ??? failure "S'il indique `Could not reach` suivi de l'adresse du STS"

            Le programme d'installation n'a pas pu joindre
            `<STS address>/api/version.php`. Vérifier l'adresse et corriger
            les fautes de frappe, puis la saisir de nouveau. Après trois
            essais échoués, le programme d'installation continue sans STS.
            Saisir l'adresse plus tard, à l'étape 8.

        ??? info "S'il demande `Use the same answers as last time and skip the questions?`"

            Une exécution précédente sur cette machine s'est arrêtée en cours
            de route. Appuyer sur Entrée (Yes) pour réutiliser les mêmes
            réponses.

        ??? info "S'il ne demande pas de mot de passe MySQL"

            MySQL est déjà configuré sur cette machine. Le programme
            d'installation lit son mot de passe dans `/root/.my.cnf`.

        ??? info "S'il indique `An existing database was found`"

            L'installation est relancée sur une machine qui contient déjà des
            données du laboratoire. Choisir **Keep a copy, then start fresh**
            (garder une copie, puis repartir de zéro) pour mettre les
            anciennes données de côté sans les perdre.


    4. Attendre la fin du programme d'installation. Il vérifie la nouvelle
       installation, puis affiche `Setup is complete.` et l'adresse à ouvrir.

        ??? info "S'il demande `Set up backups now?`"

            Choisir **Set up backups now** seulement si le serveur de
            sauvegarde, le dossier partagé ou la clé USB est déjà préparé.
            Sinon, choisir **Not now**, puis configurer les sauvegardes plus
            loin dans ce guide.

    5. Lire la liste affichée sous le titre `Install Check`. Chaque ligne
       commence par l'un de ces mots :

        | Mot | Signification |
        | --- | --- |
        | `PASS` | La vérification a réussi. |
        | `WARN` | InteLIS fonctionne, mais le réglage ne convient pas à un laboratoire. La ligne indique ce qu'il faut modifier, et la plupart donnent la commande qui le modifie. |
        | `FAIL` | InteLIS ne peut pas fonctionner correctement tant que ce point n'est pas corrigé. La ligne donne la commande qui le corrige. |
        | `SKIP` | La vérification ne s'applique pas à cette machine. |

        Exécuter chaque commande indiquée dans la liste, puis vérifier de
        nouveau :

        ```bash
        intelis check
        ```

    ### Configurer dans le navigateur


    L'assistant de configuration s'affiche en anglais, car la langue n'est
    pas encore choisie. Les libellés ci-dessous sont ceux de l'écran.

    6. Ouvrir <http://intelis/> dans un navigateur sur cette machine. Depuis
       un autre ordinateur du réseau, utiliser plutôt l'adresse IP de cette
       machine. La page **Database Setup** (configuration de la base de données) s'ouvre.
    7. Les informations de la base de données sont déjà renseignées. Le champ
       du mot de passe affiche `********`, car le mot de
       passe est déjà enregistré. Le laisser tel quel. Sélectionner **Next** (suivant).

        ![La page Database Setup. Le bouton Next est encadré.](../assets/images/setup/lab-database-setup.png)

    8. Sur **Instance Setup** (configuration de l'instance), renseigner :

        | Champ | Réponse |
        | --- | --- |
        | Instance type | **LIS with Remote Ordering Enabled** (LIS avec commande à distance). Si le laboratoire n'a pas de STS, choisir **Standalone (no Remote Ordering)** (autonome, sans commande à distance). |
        | STS URL | Déjà renseignée à l'étape 3. Si elle est vide, saisir l'adresse du STS. |
        | Setup key | La clé de configuration à 16 chiffres fournie par l'administrateur du STS, par exemple `4821-0937-5562-1048`. La saisir, puis sélectionner **Connect** (connecter). La page affiche `Connected to the STS as lab:` et le nom du laboratoire. |
        | Modules to enable | Les tests que réalise ce laboratoire. |
        | Country of installation | Le formulaire de demande du pays. |
        | Timezone | Le fuseau horaire du laboratoire. |
        | System language | La langue des écrans. |

        ![La page Instance Setup avec l'adresse du STS et la clé de configuration saisies. La clé et le bouton Connect sont encadrés.](../assets/images/setup/lab-instance-setup.png)

        Après **Connect**, vérifier que la page affiche le bon laboratoire :

        ![La page affiche Connected to the STS as lab: Central Reference Laboratory.](../assets/images/setup/lab-connected.png)

        ??? failure "S'il indique `This setup key is wrong, used or expired`"

            Vérifier que la clé ne contient pas de faute de frappe, puis la saisir
            de nouveau. Si elle échoue toujours, demander une nouvelle clé à
            l'administrateur du STS.

        ??? note "Si la page affiche une liste **Testing lab** au lieu de la clé de configuration"

            Le STS utilise une version plus ancienne, sans clés de configuration.
            Choisir dans la liste le laboratoire que dessert cette machine.

    9. Sélectionner **Next**.
    10. Sur **Admin Setup** (configuration de l'administrateur),
        saisir l'adresse e-mail (**Email ID**), le nom complet, l'identifiant de
        connexion et le mot de passe du premier administrateur. Le mot de
        passe doit compter au moins 8 caractères, dont au moins une lettre et
        un chiffre.

        ![La page Admin Setup. Le bouton Finish est encadré.](../assets/images/setup/lab-admin-setup.png)

    11. Sélectionner **Finish** (terminer). La page de connexion s'ouvre.

    ### Configurer les sauvegardes

    12. Dans un terminal, choisir où envoyer les sauvegardes :

        ```bash
        intelis backup setup
        ```

        L'exécuter sans `sudo`. La commande demande le mot de passe
        administrateur quand elle en a besoin. Elle propose une autre machine
        Linux, un dossier partagé Windows ou une clé USB.
        [Configurer les sauvegardes hors de la machine](setting-up-off-machine-backups.md)
        détaille les questions pour chaque destination.

        Les sauvegardes sont facultatives. Passer cette étape si les
        sauvegardes ont été configurées pendant l'installation, ou si aucune
        destination de sauvegarde n'est encore prête.

    ### Vérifier le laboratoire

    13. Se connecter avec l'identifiant de connexion et le mot de passe de
        l'étape 10.
    14. Vérifier les paramètres du laboratoire sous **ADMIN → Paramètres →
        Configuration générale**.
    15. Si les sauvegardes sont configurées, confirmer dans un terminal
        qu'elles fonctionnent :

        ```bash
        intelis backup status
        ```

    Pour mettre à jour cette machine plus tard, suivre
    [Mettre à jour InteLIS sur Ubuntu](updating-intelis-on-ubuntu.md).

=== "Serveur central (STS)"

    ### Installer

    1. Faire pointer l'adresse web du serveur vers cette machine dans le DNS,
       par exemple `sts.example.org`. Les laboratoires utilisent cette
       adresse pour joindre le STS. Pour utiliser plutôt l'adresse IP de la
       machine, passer cette étape.
    2. Ouvrir un terminal et télécharger le programme d'installation :

        ```bash
        cd ~ && wget -O setup.sh "https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=$(date +%s)"
        ```

    3. Lancer le programme d'installation :

        ```bash
        sudo bash setup.sh
        ```

        ??? failure "S'il s'arrête avec `This script requires an Ubuntu LTS release` ou `requires Ubuntu 22.04 or newer`"

            La machine exécute une version d'Ubuntu non LTS ou trop ancienne.
            Réinstaller la machine avec Ubuntu 26.04 LTS, ou 24.04 LTS, puis
            recommencer à l'étape 2.

    4. Répondre aux questions du programme d'installation :

        | Question | Réponse |
        | --- | --- |
        | Installation folder | Appuyer sur Entrée. |
        | What is this machine? | **Central server (STS)** (serveur central). |
        | Web address of this server | L'adresse de l'étape 1, sans `http://`. Appuyer sur Entrée si les laboratoires utilisent l'adresse IP. |
        | New MySQL root password | Un nouveau mot de passe pour cette machine, saisi deux fois. Le noter. |
        | Is this correct? | Vérifier le récapitulatif, puis appuyer sur Entrée (Yes). |

        ??? info "S'il demande `Does … reach this server?`"

            L'adresse web pointe vers une adresse que cette machine n'a pas.
            C'est normal quand un routeur ou un pare-feu redirige cette
            adresse vers ce serveur. Si c'est le cas, répondre Yes. Si
            l'adresse appartient à un autre serveur, répondre No. Puis saisir
            l'adresse correcte, ou appuyer sur Entrée pour utiliser l'adresse
            IP.

        ??? info "S'il demande `Use the same answers as last time and skip the questions?`"

            Une exécution précédente sur cette machine s'est arrêtée en cours
            de route. Appuyer sur Entrée (Yes) pour réutiliser les mêmes
            réponses.

        ??? info "S'il ne demande pas de mot de passe MySQL"

            MySQL est déjà configuré sur cette machine. Le programme
            d'installation lit son mot de passe dans `/root/.my.cnf`.

        ??? info "S'il indique `An existing database was found`"

            L'installation est relancée sur une machine qui contient déjà des
            données. Choisir **Keep a copy, then start fresh** (garder une
            copie, puis repartir de zéro) pour mettre les anciennes données de
            côté sans les perdre.


    5. Attendre la fin du programme d'installation. Il vérifie la nouvelle
       installation, puis affiche `Setup is complete.` et l'adresse à ouvrir.

        ??? info "S'il demande `Set up backups now?`"

            Choisir **Set up backups now** seulement si le serveur de
            sauvegarde, le dossier partagé ou la clé USB est déjà préparé.
            Sinon, choisir **Not now**, puis configurer les sauvegardes plus
            loin dans ce guide.

    6. Lire la liste affichée sous le titre `Install Check`. Chaque ligne
       commence par l'un de ces mots :

        | Mot | Signification |
        | --- | --- |
        | `PASS` | La vérification a réussi. |
        | `WARN` | InteLIS fonctionne, mais le réglage ne convient pas à un serveur. La ligne indique ce qu'il faut modifier, et la plupart donnent la commande qui le modifie. |
        | `FAIL` | InteLIS ne peut pas fonctionner correctement tant que ce point n'est pas corrigé. La ligne donne la commande qui le corrige. |
        | `SKIP` | La vérification ne s'applique pas à cette machine. |

        Exécuter chaque commande indiquée dans la liste, puis vérifier de
        nouveau :

        ```bash
        intelis check
        ```

    ### Configurer dans le navigateur


    L'assistant de configuration s'affiche en anglais, car la langue n'est
    pas encore choisie. Les libellés ci-dessous sont ceux de l'écran.

    7. Ouvrir l'adresse web de l'étape 4 dans un navigateur, par exemple
       `http://sts.example.org/`. Si les laboratoires utilisent l'adresse
       IP, ouvrir `http://` suivi de l'adresse IP. La page **Configuration de
       la base de données** s'ouvre.
    8. Les informations de la base de données sont déjà renseignées. Le champ
       du mot de passe affiche `********`, car le mot de
       passe est déjà enregistré. Le laisser tel quel. Sélectionner **Next**.
    9. Sur **Instance Setup**, renseigner :

        | Champ | Réponse |
        | --- | --- |
        | Instance type | **Sample Tracking System(STS)** (système de suivi des échantillons). |
        | Modules to enable | Les tests que réalisent les laboratoires. |
        | Country of installation | Le formulaire de demande du pays. |
        | Timezone | Le fuseau horaire du pays. |
        | System language | La langue des écrans. |

    10. Sélectionner **Next**.
    11. Sur **Admin Setup**, saisir
        l'adresse e-mail (**Email ID**), le nom complet, l'identifiant de
        connexion et le mot de passe du premier administrateur. Le mot de
        passe doit compter au moins 8 caractères, dont au moins une lettre et
        un chiffre.
    12. Sélectionner **Finish**. La page de connexion s'ouvre.

    ### Configurer les sauvegardes

    13. Dans un terminal, choisir où envoyer les sauvegardes :

        ```bash
        intelis backup setup
        ```

        L'exécuter sans `sudo`. La commande demande le mot de passe
        administrateur quand elle en a besoin. Elle propose une autre machine
        Linux, un dossier partagé Windows ou une clé USB.
        [Configurer les sauvegardes hors de la machine](setting-up-off-machine-backups.md)
        détaille les questions pour chaque destination.

        Les sauvegardes sont facultatives. Passer cette étape si les
        sauvegardes ont été configurées pendant l'installation, ou si aucune
        destination de sauvegarde n'est encore prête.

    ### Vérifier le serveur

    14. Se connecter avec l'identifiant de connexion et le mot de passe de
        l'étape 11.
    15. Vérifier les paramètres sous **ADMIN → Paramètres → Configuration
        générale**.
    16. Depuis un ordinateur d'un laboratoire, ouvrir l'adresse web de
        l'étape 4. La page de connexion d'InteLIS s'affiche.
    17. Si les sauvegardes sont configurées, confirmer dans un terminal
        qu'elles fonctionnent :

        ```bash
        intelis backup status
        ```

    Pour mettre à jour cette machine plus tard, suivre
    [Mettre à jour InteLIS sur Ubuntu](updating-intelis-on-ubuntu.md).
