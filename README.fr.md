<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/docs/cover.fr.png" alt="VS Code for Pelican Panel"></p>

<h1 align="center">VS Code pour Pelican Panel</h1>

<p align="center">Modifiez les fichiers de vos serveurs de jeu dans <b>VS Code</b>, dans le navigateur ou sur votre ordinateur.<br>Console, boutons d'alimentation et <b>shell SSH</b> intégrés, permissions des sous-utilisateurs respectées.</p>

<p align="center"><a href="https://github.com/olligatorugef/pelican_vscode/blob/main/README.md">English</a> · <a href="https://github.com/olligatorugef/pelican_vscode/releases">Releases</a> · MIT</p>

---

<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/docs/screen-1.fr.png" alt="VS Code dans le navigateur"></p>
<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/docs/screen-2.fr.png" alt="Le menu VS Code et les commandes d’alimentation"></p>

## Ce que ça fait

Un menu **VS Code** apparaît sur la page **Fichiers** de chaque serveur :

| | |
|---|---|
| **Ouvrir VS Code dans le navigateur** | VS Code complet (version open source Code - OSS) servi par votre panel. Rien à installer pour vos utilisateurs. Thèmes et extensions de langage depuis [Open VSX](https://open-vsx.org). |
| **Ouvrir dans VS Code sur mon ordinateur** | Ouvre le serveur comme un dossier dans le VS Code de l'utilisateur (aussi VS Code Insiders, Cursor et VSCodium) avec l'extension gratuite **Pelican Panel**. |
| **Révoquer les accès VS Code** | Coupe d'un coup toutes les fenêtres VS Code ouvertes sur ce serveur. |

Dans les deux VS Code :

- **Fichiers** : ouvrir, modifier, enregistrer, créer, renommer, déplacer et supprimer fichiers et dossiers.
- **Console** : console du serveur en direct dans le terminal ; tapez une commande puis Entrée (`Ctrl+Alt+C`).
- **Alimentation** : nom et état du serveur dans la barre d'état ; cliquez pour démarrer, arrêter, redémarrer ou tuer.
- **Trouver un fichier** : recherche dans tout le serveur par nom (`Ctrl+P`).
- **Shell** : un terminal dans le conteneur du serveur (`Ctrl+Alt+S`), voir [SSH et shell](#ssh-et-shell).
- **Rafraîchissement en direct** : les fichiers modifiés par le serveur apparaissent dans l'explorateur et les éditeurs ouverts.
- **Lecture seule** pour les utilisateurs sans la permission `file.create`.

## Sécurité

- Tout passe par l'API du panel, avec **les permissions de l'utilisateur** (`file.read`, `file.update`, `control.console`...). Un sous-utilisateur sans `file.read` ne voit même pas le bouton.
- VS Code reçoit un **jeton limité à un seul serveur**, jamais la session de l'utilisateur. Il dure 12 heures dans le navigateur et 30 jours sur un ordinateur (réglable). Seule une empreinte SHA-256 est stockée.
- Chaque modification est inscrite dans le **journal d'activité** du serveur, marquée `via: vscode`.
- Les utilisateurs révoquent leurs accès depuis la page Fichiers. Les jetons expirés sont supprimés chaque jour.

## Permissions et Pelican MCP

Le plugin ajoute ses propres permissions de sous-utilisateur dans **Serveur → Utilisateurs**. Elles s'ajoutent aux permissions fichiers, console et SFTP du panel, qui décident toujours de ce qui peut être lu et modifié. Le propriétaire du serveur et les admins les ont toujours.

| Permission | Permet | Demande aussi |
| --- | --- | --- |
| `vscode.web` | VS Code dans le navigateur | Fichier : lire |
| `vscode.desktop` | VS Code sur l'ordinateur de l'utilisateur | Fichier : lire |
| `vscode.ssh` | Shell dans le conteneur (SSH et terminal VS Code) | Contrôle : console, Fichier : SFTP |

Retirer une permission ferme aussi les fenêtres VS Code déjà ouvertes avec. Les sous-utilisateurs existants doivent recevoir ces permissions pour ouvrir VS Code.

Avec le plugin [Pelican MCP](https://github.com/olligatorugef/pelican_mcp), les assistants IA reçoivent aussi `vscode_links` : les liens navigateur, PC et SSH que l'utilisateur peut utiliser (scope `files:read`).

## Installation

1. Installez le plugin depuis la page des plugins de Pelican (ou copiez ce dossier dans `plugins/vscode` puis lancez `php artisan p:plugin:install vscode`).
2. **VS Code dans le navigateur** : ouvrez les paramètres du plugin, activez **Installer ou mettre à jour VS Code pour le Web** et enregistrez. Ou lancez :
   ```bash
   php artisan vscode:install-web
   ```
   Environ 65 Mo sont téléchargés (Code - OSS compilé par le workflow GitHub Actions de ce dépôt) dans `storage/app/vscode-web`.
3. **VS Code sur l'ordinateur** : les utilisateurs installent une fois l'extension **Pelican Panel** (`xolli.pelican-remote`), ou glissent `pelican-remote.vsix` depuis les [releases](https://github.com/olligatorugef/pelican_vscode/releases) dans VS Code.

### Paramètres

| Paramètre | Défaut | `.env` |
|---|---|---|
| VS Code dans le navigateur | activé | `VSCODE_WEB_ENABLED` |
| VS Code sur l'ordinateur | activé | `VSCODE_DESKTOP_ENABLED` |
| Magasin d'extensions Open VSX | activé | `VSCODE_OPEN_VSX` |
| Durée d'un accès navigateur | 12 heures | `VSCODE_WEB_TOKEN_HOURS` |
| Durée d'un accès ordinateur | 30 jours | `VSCODE_DESKTOP_TOKEN_DAYS` |
| Plus gros fichier ouvrable | 50 Mo | `VSCODE_MAX_FILE_SIZE` |
| Shell (SSH et terminal VS Code) | désactivé | `VSCODE_SSH_ENABLED` |
| Port de l'agent SSH | 2222 | `VSCODE_SSH_PORT` |

## Fonctionnement

```
Navigateur ──> panel /vscode/{serveur} ──> VS Code pour le Web (fichiers statiques servis par le panel)
                                                │  extension « Pelican Panel » intégrée
VS Code de bureau + extension ─────────────────┤
                                                ▼
                       panel /api/vscode/servers/{serveur}/...  (jeton bearer, CORS)
                                                ▼
                                 Wings (fichiers, console, alimentation)
```

L'extension VS Code du dossier `extension/` tient en un seul fichier JavaScript. Elle tourne dans le navigateur comme dans VS Code de bureau, et n'utilise que `fetch`.

## SSH et shell

Donnez à vos utilisateurs un vrai shell **dans le conteneur de leur serveur**, depuis n'importe quel client SSH ou directement depuis le terminal de VS Code :

```bash
ssh <utilisateur du panel>.<id du serveur>@<adresse du nœud> -p 2222
```

- Mêmes identifiants que le SFTP : le **mot de passe du panel** ou une **clé SSH** ajoutée dans le compte. Les règles de connexion du panel s'appliquent toujours.
- Il faut la permission **console** (`control.console`) et l'accès **SFTP**. Les autres sont refusés.
- Le shell tourne avec l'utilisateur non privilégié du conteneur (jamais root), dans `/home/container`, dans les limites du serveur. Le serveur doit être démarré.
- Dans VS Code : **Pelican: Open a shell in the server** (`Ctrl+Alt+S`), ou **Pelican shell** dans le menu **+** du terminal.

Il faut un petit agent sur chaque nœud Wings (Node.js 18+). Installez-le sur le nœud :

```bash
curl -fsSL https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/agent/install.sh | sudo bash
```

Activez ensuite **Shell (SSH et terminal VS Code)** dans les paramètres du plugin, et ouvrez le **port TCP 2222** sur le pare-feu et la box du nœud. L'agent sert le SSH et le terminal VS Code (WebSocket chiffré avec le certificat de Wings) sur ce seul port. Il lit `/etc/pelican/config.yml` et fait vérifier chaque connexion par le panel. Réglages dans `/etc/pelican-vscode-ssh.env` (`PORT`, `IDLE_TIMEOUT_MINUTES`, `MAX_SESSIONS_PER_SERVER`).

## Compiler VS Code pour le Web vous-même

Lancez le workflow **Build VS Code for the Web** (onglet Actions) avec une version de VS Code. Il compile `microsoft/vscode` (`gulp vscode-web-min`) et joint `vscode-web-<version>.tar.gz` à une release. Pointez `VSCODE_WEB_DOWNLOAD` vers votre fork si vous voulez.

## Licence

MIT © X_olli. VS Code pour le Web est compilé depuis [Code - OSS](https://github.com/microsoft/vscode) (MIT). « Visual Studio Code » est une marque de Microsoft ; ce projet n'est pas affilié à Microsoft.
