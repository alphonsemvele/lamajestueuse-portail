# Contrôle de présence

Sous-module de **Personnel & paie**. Il reçoit les passages des pointeuses
Hikvision, en tire la présence de chaque journée (arrivée, sortie, retard,
absence), permet à la RH de justifier des absences et de corriger des oublis,
et affiche la synthèse du mois jusque sur le bulletin de paie.

Branche : `module-controle-presence`. Rien n'a été déployé.

---

## 1. Vue d'ensemble

```
 Pointeuse Hikvision ── HTTPS POST (HTTP Listening) ──► /api/pointeuses/{jeton}/evenements
   (sur le site)                                              │
        ▲                                                     ▼
        │ ISAPI Digest (rattrapage,             NormalisationEvenement  (lit toutes les formes)
        │ même réseau ou VPN)                                 │  ne garde que les « vérifications réussies »
        └── php artisan pointeuses:rattraper ──►  ReceptionPointeuse
                                                   ├─ badgeages   : archive brute, dédoublonnée (serialNo)
                                                   ├─ résolution  : n° pointeuse → carte → matricule
                                                   ├─ check_ins   : 1er passage = arrivée, dernier = sortie
                                                   └─ pointages   : journal du lecteur (écran « Présence »)

 Bouton « Pointer » du tableau de bord ── (réseau de l'établissement seulement) ──► check_ins (source manuel)
 Correction RH ─────────────────────────────────────────────────────────────────► check_ins (source correction)

 CalculPresence (jours + synthèse) ──► Aujourd'hui · Registre · Fiche agent · Mes présences · Bulletin
```

Points clés :

- **Une seule table de présence quotidienne : `check_ins`**, celle du bouton
  « Pointer » déjà existant. Une colonne `source` dit d'où vient la journée :
  `manuel`, `pointeuse` ou `correction`. Le pointage manuel continue de
  fonctionner comme avant.
- **Les passages bruts (`badgeages`) ne sont jamais modifiés**, sauf pour être
  rattachés à une personne quand leur numéro était inconnu.
- La journée est **recalculée à chaque passage** à partir de tous les passages
  du jour : l'ordre d'arrivée des événements (rattrapage) n'a pas d'effet.
- Une journée **corrigée par la RH fait foi** : un passage arrivé ensuite ne la
  modifie plus.
- **Tout se lit à l'heure de Douala** (`Africa/Douala`, UTC+1). Un appareil
  resté en UTC+8 annonce `21:59+08:00` : le portail enregistre 14:59.

### Rapport avec l'existant (relais et journal du lecteur)

Le dépôt contenait déjà un premier dispositif (journal `pointages`, écran
*Personnel › Présence*, relais `hikvision:relais`, adresse
`/api/lecteur/pointage/{jeton}` dérivée du secret du relais). Il est conservé
tel quel :

- la nouvelle réception alimente aussi le journal `pointages`, donc l'écran
  « Présence » et « Arrivée / Départ » continuent de se remplir ;
- l'ancienne adresse `/api/lecteur/pointage/{jeton}` archive désormais elle
  aussi ses passages dans `badgeages` et `check_ins` (sans pointeuse
  associée, donc sans dédoublonnage par serialNo — par le contenu) ;
- seule correction apportée au code existant : `LecturePointage` ramène
  l'heure à celle de Douala (l'appareil en UTC+8 décalait la date).

À terme il faudra choisir une seule adresse (voir « À décider »).

---

## 2. Modèle de données

Migration : `database/migrations/2026_12_08_100000_controle_de_presence.php`.

| Table | Rôle | Colonnes principales |
|---|---|---|
| `pointeuses` | Les appareils | `nom`, `modele`, `numero_serie`, `employeur_id` (facultatif), `adresse_locale` (rattrapage), `jeton` (48 car., unique), `actif`, `dernier_contact_le`, `derniere_ip`, `dernier_serial` |
| `badgeages` | Passages bruts | `pointeuse_id`, `serial_no`, `cle` (unique : `p{pointeuse}-s{serial}` ou empreinte du contenu), `numero_employe`, `numero_carte`, `user_id` (résolu ou null), `horodatage` (heure de Douala), `jour`, `major`, `minor`, `mode_verification`, `sens` (`entree`/`sortie` si l'appareil le demande), `source` (`push`/`rattrapage`/`import`), `charge` (JSON, sans image) |
| `check_ins` (existante) | Présence du jour | + `source` (`manuel`/`pointeuse`/`correction`), `passages` |
| `users` (existante) | Identifiants | + `numero_pointeuse` (facultatif, unique), `numero_carte` (unique), `horaire_travail_id` |
| `employeurs` (existante) | | + `horaire_travail_id` |
| `horaires_travail` | Horaires | `nom`, `heure_arrivee`, `heure_depart`, `tolerance_minutes`, `jours_ouvres` (ISO 1–7), `par_defaut` |
| `justifications_absence` | Congé, maladie, mission, permission, formation, autre | `user_id`, `type`, `du`, `au`, `motif`, `piece` (disque privé), `statut` (`en_attente`/`validee`/`refusee`), `saisi_par`, `decide_par`, `decide_le` |
| `corrections_presence` | Oublis de badge, pannes | `user_id`, `jour`, `heure_arrivee`, `heure_depart`, `motif` (obligatoire), `avant` (JSON de l'état précédent), `saisi_par` |
| `reglages_presence` | Ligne unique | `reseaux_autorises` (texte), `proposer_retenue_absences` (faux par défaut) |

Note sur les heures : `check_ins` garde des instants dans le fuseau de
l'application (UTC), comme avant ; `badgeages.horodatage` (comme
`pointages.moment` du journal existant) garde l'heure légale de Douala. La
classe `PresenceQuotidienne` fait les conversions (`heureLocale`, `versLocale`).

### Qui est qui dans la pointeuse

Résolution d'un passage, dans l'ordre :

1. `users.numero_pointeuse` = `employeeNoString` (saisi par la RH sur la fiche) ;
2. `users.numero_carte` = `cardNo` ;
3. le matricule : tel quel, ou sous la forme du groupe — `260147` désigne
   `LM-260147`.

Le DS-K1T321MFWX **refuse les lettres** dans `employeeNo` : on y enregistre donc
les **chiffres du matricule** (`LM-260147` → `260147`), ce que fait déjà
`hikvision:personnel`. Un numéro inconnu est gardé sans titulaire ; il apparaît
dans *Pointeuses › Numéros inconnus*, où on l'associe à un agent d'un clic
(le numéro lui est attribué et tous ses passages en attente le suivent).

### Événements retenus comme « passage »

Seulement `major = 5` (contrôle d'accès) **et** un `minor` de
« vérification réussie », **et** un `employeeNoString` ou un `cardNo` non nul.
Liste dans `config/presence.php` (`codes_reussite`) :

| minor | Sens |
|---|---|
| 1 | carte valide |
| 2 | carte + code |
| 38 | empreinte |
| 40 | carte + empreinte |
| 43 | carte + empreinte + code |
| 46 | empreinte + code |
| 75 | visage |
| 77 | visage + empreinte |
| 80 | visage + code |
| 83 | visage + carte |
| 86 | visage + code + empreinte |
| 89 | visage + carte + empreinte |
| 104, 107, 112 | numéro + empreinte / + empreinte + code / + visage |

Ignorés (réponse 200, rien d'enregistré) : échecs (76 visage non reconnu,
39 empreinte refusée, 9 carte inconnue…), portes (21, 22), alarmes, autres
`major`, battements de cœur. Les codes 1, 38, 75, 76 et 22 ont été observés sur
l'appareil ; les autres viennent de la documentation ISAPI et sont à vérifier
si l'appareil est réglé dans un mode combiné.

---

## 3. Installation

```bash
git checkout module-controle-presence
composer install
php artisan migrate            # une migration : 2026_12_08_100000_controle_de_presence
npm ci && npm run build
php artisan test --compact     # 818 tests, sqlite en mémoire
```

Aucun seeder n'est nécessaire : les écrans sont dans le module *Personnel &
paie* existant. Sans horaire saisi, celui du `.env` s'applique (8 h – 17 h,
tolérance 15 min, lundi–vendredi).

Après déploiement :

1. *Personnel › Contrôle de présence › Pointeuses* : **ajouter la pointeuse** ;
   copier l'adresse affichée.
2. *Horaires* : créer l'horaire par défaut, puis ceux des employeurs au besoin.
3. Renseigner `PRESENCE_DEBUT_SUIVI` (jour de mise en service), sinon tous les
   jours ouvrés antérieurs sans passage compteraient comme absences
   (les jours d'avant la création du compte ne comptent jamais).
4. Déclarer le réseau de l'établissement (section 7).

---

## 4. Configuration de la pointeuse Hikvision (DS-K1T321MFWX, firmware V3.9.x)

Dans l'interface web de l'appareil (navigateur, `https://<ip-de-la-pointeuse>`,
compte `admin`) :

### 4.1 Heure : UTC+1 et NTP

L'appareil est actuellement en **UTC+8** (réglage d'usine).

*Configuration › Système › Paramètres système › Paramètres de l'heure* :

- Fuseau horaire : **(GMT+01:00) Afrique centrale de l'Ouest** (Lagos, Douala…).
  Pas d'heure d'été.
- Mode : **NTP**, serveur `pool.ntp.org` (ou `africa.pool.ntp.org`), port 123,
  intervalle 60 min. À défaut d'accès Internet de l'appareil : « Synchroniser
  avec l'ordinateur ».
- Alternative en ligne de commande depuis un poste du site :
  `php artisan hikvision:heure` (commande existante ; `--voir` pour vérifier).

Le portail convertit de toute façon l'heure annoncée (il lit le décalage
`+08:00`), mais un appareil à l'heure évite les incohérences à l'écran de la
pointeuse et dans son propre journal.

### 4.2 Réseau : IP fixe

*Configuration › Réseau › Paramètres réseau › TCP/IP* : désactiver le DHCP,
donner une **adresse fixe** (ex. `192.168.1.64`), passerelle et **DNS**
(obligatoire : l'appareil doit résoudre le nom du portail). Réserver cette
adresse dans le routeur.

### 4.3 Personnes : employeeNo = chiffres du matricule

Chaque personne doit avoir dans l'appareil comme **numéro d'employé les
chiffres de son matricule** (`LM-260147` → `260147`). La commande existante
`php artisan hikvision:personnel` le fait depuis le fichier du personnel ; à la
main : *Gestion des personnes › Ajouter*, « N° d'employé ». Si un numéro
différent est inévitable, le saisir sur la fiche de l'agent (onglet *Présence*,
« Numéro dans la pointeuse »). Les cartes peuvent aussi être déclarées
(« Numéro de carte »).

### 4.4 Envoi des événements : HTTP Listening en HTTPS

*Configuration › Réseau › Paramètres avancés › HTTP Listening* (selon les
versions : *Réseau › Service réseau › Hôte d'écoute HTTP*, API `httpHosts`) :

| Champ | Valeur |
|---|---|
| Activer | oui |
| Protocole | **HTTPS** |
| Format d'adresse | Nom de domaine (hostname) |
| Adresse / nom d'hôte | `lamajestueuse.com` (le nom du portail, sans `https://`) |
| Port | 443 |
| URL | `/api/pointeuses/<jeton>/evenements` (partie chemin de l'adresse copiée) |
| Format | JSON |
| Authentification | **aucune** (le jeton de l'URL fait office de secret) |

Ou, depuis un poste qui atteint l'appareil :
`php artisan hikvision:abonner --jeton=<jeton> --portail=https://lamajestueuse.com`.

Activer aussi, si proposé, l'envoi des événements de contrôle d'accès
(*Événement › Contrôle d'accès › Lier : envoyer au centre de surveillance /
notifier le centre*). L'envoi de l'image n'est pas nécessaire (elle est ignorée).

### 4.5 Tester

1. Présenter un doigt, un visage ou une carte reconnus.
2. *Pointeuses* : le « dernier contact » se met à jour (même un battement de
   cœur suffit), « passages aujourd'hui » augmente.
3. *Contrôle de présence › Aujourd'hui* : la personne passe en « Présent ».
4. Si le numéro est inconnu : il apparaît dans *Numéros inconnus*.

La réponse du portail est toujours `200` rapide (même pour un événement ignoré),
sauf jeton inconnu ou pointeuse désactivée (`404`). Si le jeton fuit :
« Générer une nouvelle adresse » puis la reporter dans l'appareil.

---

## 5. Rattrapage (`pointeuses:rattraper`)

Quand le portail n'a pas reçu des passages (coupure Internet du site, portail
indisponible, envoi mal réglé), on va les relire dans la pointeuse :

```bash
php artisan pointeuses:rattraper              # toutes les pointeuses actives
php artisan pointeuses:rattraper 3            # la pointeuse n° 3
php artisan pointeuses:rattraper --depuis=0   # tout relire (les doublons sont ignorés)
```

- Lit `POST /ISAPI/AccessControl/AcsEvent?format=json` (major 5) **après le
  dernier `serialNo` connu**, par pages (`POINTEUSE_RATTRAPAGE_PAR_PAGE`), en
  authentification **Digest**.
- **Ne fonctionne que si la machine qui lance la commande atteint l'appareil**
  (même réseau, ou VPN vers le site). Le portail hébergé sur Internet ne le
  peut pas : lancer la commande depuis un poste du site qui a le code et un
  `.env` pointant vers la base du portail, ou via un VPN.
- Adresse : `adresse_locale` de la pointeuse, sinon `HIKVISION_URL`.
  Identifiants : `HIKVISION_UTILISATEUR` / `HIKVISION_MOT_DE_PASSE` du `.env`
  (jamais en base ni dans le code). Certificat auto-signé accepté
  (`HIKVISION_VERIFIER_CERTIFICAT=false`).
- Idempotent : relancer ne crée aucun doublon.
- Planification possible sur le poste du site (cron toutes les 15 min) :
  `*/15 * * * * php /chemin/artisan pointeuses:rattraper`.

---

## 6. Variables `.env`

| Variable | Défaut | Rôle |
|---|---|---|
| `PRESENCE_FUSEAU` | `Africa/Douala` | Fuseau de référence |
| `PRESENCE_DEBUT_SUIVI` | vide | Premier jour suivi (AAAA-MM-JJ) |
| `PRESENCE_HEURE_ARRIVEE` / `_DEPART` | `08:00` / `17:00` | Horaire de repli |
| `PRESENCE_TOLERANCE_MINUTES` | `15` | Tolérance de repli |
| `PRESENCE_FERIES_MOBILES` | vide | Fêtes mobiles de l'année (AAAA-MM-JJ, virgules) |
| `POINTAGE_RESEAUX_AUTORISES` | vide | IP / CIDR du réseau de l'établissement |
| `POINTAGE_LIBRE_SI_NON_CONFIGURE` | vide (auto) | Liste vide : `true` laisse passer, `false` refuse ; vide = permis seulement en `local`/`testing` |
| `TRUSTED_PROXIES` | vide | Proxys de l'hébergeur (IP/CIDR ou `*`) |
| `POINTEUSE_RATTRAPAGE_PAR_PAGE` | `30` | Taille des pages ISAPI |
| `POINTEUSE_RATTRAPAGE_PAGES_MAX` | `200` | Garde-fou |
| `HIKVISION_URL`, `HIKVISION_UTILISATEUR`, `HIKVISION_MOT_DE_PASSE` | — | Existantes : accès ISAPI (rattrapage) |

Jours fériés fixes pris en compte : 1er janvier, 11 février, 1er mai, 20 mai,
15 août, 25 décembre (`config/presence.php`).

---

## 7. Pointage manuel limité au réseau de l'établissement

Le bouton « Pointer » du tableau de bord (route `checkin.store`) n'est accepté
que si l'**adresse IP publique** du visiteur, vue par le portail hébergé, figure
dans la liste autorisée. Les pointeuses (API à jeton) ne sont **pas**
concernées.

- **Liste** : `POINTAGE_RESEAUX_AUTORISES` (ex. campus actuel :
  `POINTAGE_RESEAUX_AUTORISES="143.105.152.128"`), complétée par ce que la DRH
  ou un administrateur saisit dans *Pointeuses › Pointage manuel* (une
  adresse ou plage par ligne). IPv4, IPv6 et CIDR (`10.0.0.0/8`,
  `2001:db8::/48`) sont acceptés (`Symfony IpUtils`). L'écran affiche
  l'adresse sous laquelle vous êtes vu, pour vérifier.
- **Refus** : message « Le pointage n'est possible que depuis le réseau de
  l'établissement », trace dans le journal applicatif (`Log::warning`, IP +
  utilisateur) et dans le journal d'accès du portail (action
  `pointage_refuse`). Le tableau de bord masque le bouton hors réseau et le dit.
- **Liste vide — décision** : *refus* en production (un pointage possible de
  partout ne prouverait rien). En `local` et `testing` le pointage reste libre
  pour pouvoir développer. `POINTAGE_LIBRE_SI_NON_CONFIGURE=true|false` force
  l'un ou l'autre. **Conséquence au déploiement : tant que le réseau n'est pas
  déclaré, plus personne ne peut pointer à la main.**
- **IP réelle derrière un proxy** : Laravel ne croit `X-Forwarded-For` que des
  proxys déclarés de confiance. `TRUSTED_PROXIES` (lu dans
  `config/presence.php`, appliqué dans `AppServiceProvider` via
  `TrustProxies::at()`) :
  - hébergement mutualisé sans proxy (cas probable) : **laisser vide** ;
  - derrière Cloudflare / un répartiteur : mettre ses plages d'adresses ;
  - `*` seulement si le serveur n'est joignable que par le proxy de
    l'hébergeur (sinon n'importe qui peut forger l'en-tête et se faire passer
    pour le réseau de l'établissement).
  Pour vérifier : ouvrir *Pointeuses* depuis le campus ; « Vous êtes vu depuis
  l'adresse … » doit montrer l'IP publique du campus, pas celle du proxy.
- **Limites** : un employé connecté au Wi-Fi du site depuis le parking pointe ;
  un VPN qui sort par le site aussi. L'adresse publique du site peut changer
  (box grand public) : demander une IP fixe au fournisseur. Une liste par
  employeur/site n'est pas faite (voir pistes).

---

## 8. Calcul de la présence

`App\Services\Presence\CalculPresence`, à l'heure de Douala. Pour chaque jour :

| Statut | Règle |
|---|---|
| `a_venir` | jour postérieur à aujourd'hui |
| `non_suivi` | avant `PRESENCE_DEBUT_SUIVI` ou avant la création du compte |
| `ferie` / `non_ouvre` | férié, ou jour hors horaire (une présence s'y note, ses heures comptent) |
| `retard` | arrivée > heure d'arrivée + tolérance ; le retard compté part de l'heure d'arrivée (8 h 40 pour 8 h = 40 min) |
| `depart_anticipe` | sortie avant l'heure de départ (sans retard) |
| `present` | sinon, s'il y a une arrivée |
| `justifie` | aucune arrivée et justification **validée** couvrant le jour |
| `absent` | rien de cela (une justification *en attente* est signalée sans couvrir) |

Synthèse : jours ouvrés passés, jours ouvrés du mois (assiette du prorata),
présents, absences justifiées / non justifiées, retards et minutes cumulées,
départs anticipés, heures travaillées (arrivée → sortie) et attendues.

Horaire suivi : celui de l'agent (fiche), sinon de son employeur de
rattachement, sinon l'horaire « par défaut », sinon celui du `.env`.

---

## 9. Écrans et droits

Menu *Personnel & paie › Contrôle de présence* :

| Écran | Route | Lecture | Écriture |
|---|---|---|---|
| Aujourd'hui | `personnel.controle.jour` | accès au module | — |
| Registre du mois (+ CSV) | `personnel.controle.registre(.export)` | accès au module | — |
| Absences & corrections | `personnel.controle.absences` | accès au module | rôles de gestion |
| Horaires | `personnel.controle.horaires` | accès au module | rôles de gestion |
| Pointeuses | `personnel.controle.pointeuses` | rôles de gestion | rôles de gestion ; pointeuse sans employeur et réglages : DRH ou admin |
| Fiche agent › Présence | `personnel.agents.show` | accès au module | `personnel.presence.agent` |
| Bulletin › Présence du mois | `personnel.paie.bulletin` | accès au module | `personnel.paie.retenue-absences` |
| Mes présences | `mes-passages.index` (« Arrivée / Départ ») | soi seul | — |

Tout est limité au **périmètre RH** de l'utilisateur (`duPerimetreRh`,
`verifierPersonne`, `verifierEntite`), comme le reste du module. Export : CSV
point-virgule + BOM, comme le fichier du personnel (pas de bibliothèque Excel
dans le projet).

---

## 10. Lien avec la paie

- Le détail du bulletin affiche la **présence du mois** (présents, absences,
  retards, heures). Elle ne change rien au calcul.
- **Retenue pour absences non justifiées** : *désactivée par défaut*. Activée
  par la DRH (*Pointeuses › réglages*), elle est seulement **proposée** sur les
  brouillons : `salaire de base / jours ouvrés du mois × absences`. Le
  gestionnaire l'ajoute d'un clic ; elle devient un **ajustement** du mois
  (libellé « Absences non justifiées (n j) », motif détaillé), retirable comme
  les autres. Jamais posée automatiquement, jamais deux fois, jamais sur un
  bulletin validé ou payé. Le montant est recalculé côté serveur.

---

## 11. Test manuel avec curl

Sur une base de développement (jamais la production), après avoir créé une
pointeuse et copié son jeton :

```bash
JETON=xxxxxxxx…   # 48 caractères, écran Pointeuses
URL=http://localhost:8000/api/pointeuses/$JETON/evenements

# Comme l'appareil : multipart, partie event_log (+ une image facultative)
curl -s -X POST "$URL" \
  -F 'event_log={"ipAddress":"192.168.1.64","dateTime":"2026-11-13T07:58:12+01:00","eventType":"AccessControllerEvent","AccessControllerEvent":{"deviceName":"Entrée IUM","majorEventType":5,"subEventType":75,"employeeNoString":"260147","serialNo":512,"currentVerifyMode":"cardOrFaceOrFp","attendanceStatus":"undefined"}};type=application/json'
# → {"recu":true,"recus":1,"passages":1,"nouveaux":1,"doublons":0,…}

# Le même une seconde fois → "nouveaux":0,"doublons":1

# JSON brut, horloge restée en UTC+8 (enregistré à 14:59:54 heure de Douala)
curl -s -X POST "$URL" -H 'Content-Type: application/json' \
  -d '{"major":5,"minor":1,"time":"2026-11-12T21:59:54+08:00","cardNo":"1710198628","employeeNoString":"1","serialNo":34}'

# Battement de cœur → 200, rien d'enregistré
curl -s -X POST "$URL" -H 'Content-Type: application/json' -d '{"eventType":"heartBeat"}'

# Jeton inconnu → 404
curl -s -o /dev/null -w '%{http_code}\n' -X POST http://localhost:8000/api/pointeuses/inconnu/evenements
```

---

## 12. Tests

```bash
php artisan test --compact tests/Unit/NormalisationEvenementTest.php \
  tests/Feature/Modules/ReceptionPointeuseTest.php \
  tests/Feature/Modules/RattrapagePointeuseTest.php \
  tests/Feature/Modules/ControlePresenceTest.php \
  tests/Feature/PointageReseauTest.php
```

Couvrent : formes d'envoi (multipart `event_log` / `AccessControllerEvent`,
JSON, AcsEvent, battement, illisible), conversion UTC+8 → Douala, doublons,
jeton inconnu / pointeuse désactivée, résolution par numéro / carte /
matricule, premier-dernier passage, mixage avec le pointage manuel, journée
corrigée intouchable, rattrapage paginé (`Http::fake`, aucun appareil
contacté), calcul retard / départ anticipé / absence / justification /
férié / horaires, écrans et périmètre RH, réglages, association des numéros
inconnus, paie (synthèse, retenue proposée seulement si activée et sur
demande), réseau (IP, CIDR, IPv6, liste vide, X-Forwarded-For non cru).

---

## 13. Limites et pistes

- **Une seule présence par jour** : pas de gestion des pauses ni des journées
  de nuit à cheval sur minuit (le passage de 23 h 50 et celui de 0 h 10 font
  deux journées).
- **Le sens** (`attendanceStatus`) est archivé mais pas utilisé : premier
  passage = arrivée, dernier = sortie. Un seul passage dans la journée = arrivée
  sans sortie (« sortie non badgée » à l'écran).
- **Agent à plusieurs employeurs** : un seul horaire (le sien, ou celui de
  l'employeur de rattachement) ; la présence n'est pas ventilée par contrat.
- **Fêtes mobiles** à saisir chaque année dans le `.env`.
- **Pas de demande d'absence par l'employé** : la RH saisit. Piste : un
  formulaire dans « Mes présences » qui crée une justification *en attente*.
- **Liste de réseaux par employeur/site** : non faite (une liste globale).
- **Export Excel natif** : non fait (le projet n'a pas de bibliothèque
  tableur) ; le CSV s'ouvre dans Excel.
- **Contrats** : les jours d'avant l'embauche (date de début de contrat) ne
  sont pas exclus, seuls ceux d'avant la création du compte et
  `PRESENCE_DEBUT_SUIVI` le sont.
- Pas de notification (retard, absence) — piste : courriel quotidien au
  responsable.

## 14. Reste à faire / à décider

1. **Une seule adresse de réception** : garder la nouvelle
   (`/api/pointeuses/{jeton}/evenements`, un jeton par appareil, révocable) et
   retirer à terme l'ancienne (`/api/lecteur/pointage/{jeton}` dérivée du
   secret du relais), ou l'inverse. Les deux fonctionnent en attendant.
2. **Deux écrans proches** : *Présence* (journal brut du lecteur, existant) et
   *Contrôle de présence* (calcul RH). Fusionner ou renommer.
3. **Réseau de l'établissement** : confirmer l'IP publique fixe du campus
   (143.105.152.128 relevée) et des autres sites, et le réglage
   `TRUSTED_PROXIES` de l'hébergeur — **avant** de déployer, sinon le bouton
   « Pointer » est refusé à tous.
4. **Horaires réels** de chaque institut, tolérance, samedi travaillé ou non.
5. **Date de mise en service** (`PRESENCE_DEBUT_SUIVI`).
6. **Politique de retenue** : activer ou non la proposition ; la base du
   prorata (salaire de base seul, ou brut) ; sort des retards (aucune retenue
   prévue).
7. Vérifier sur l'appareil les codes `minor` des modes combinés si on les
   utilise (section 2).
8. Corriger l'heure de la pointeuse (UTC+1 + NTP) et lui donner une IP fixe.
