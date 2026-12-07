import { Link, router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import Avatar from '@/components/avatar';
import Icon from '@/components/icon';
import PhotoField from '@/components/photo-field';
import { type Horaire, type JourPresence, ListeJours, type SynthesePresence, TuilesSynthese } from '@/components/presence';
import { Card, ErrorSummary, Input, Select, Textarea } from '@/components/ui';
import PersonnelLayout from '@/layouts/personnel-layout';
import { type Cadrage, lireCadrage, pourEnvoi } from '@/lib/cadrage';
import { cn, routes } from '@/lib/utils';
import { Bouton, Champ, fcfa, Modale, Statut, Tableau, Vide } from '../parts';

interface Agent {
    /** Le dossier RH, absent tant que rien n'y a été saisi. */
    id: number | null;
    dossierOuvert: boolean;
    /** Le compte du portail : c'est lui qui identifie la fiche. */
    userId: number;
    nom: string | null;
    prenom: string;
    nomFamille: string | null;
    poste: string | null;
    entite: string | null;
    matricule: string | null;
    email: string | null;
    telephone: string | null;
    photoUrl: string | null;
    photoCadrage: Cadrage | null;
    initiales: string | null;
    dateNaissance: string | null;
    lieuNaissance: string | null;
    situationFamiliale: string | null;
    enfants: number;
    cni: string | null;
    numeroCnps: string | null;
    adresse: string | null;
    urgenceNom: string | null;
    urgenceTelephone: string | null;
    observations: string | null;
    anciennete: number | null;
    /** L'employeur choisi par la RH ; null quand il se déduit. */
    employeurChoisi: number | null;
    /** Celui finalement retenu, déduit ou choisi ; null s'il faut trancher. */
    employeurRetenu: { id: number; sigle: string; nom: string } | null;
    employeursPossibles: { id: number; sigle: string; nom: string }[];
    rattachementATrancher: boolean;
    /** Ce qui se déduirait si la RH ne choisissait rien. */
    employeurDeduit: string | null;
}

interface Diplome {
    id: number;
    intitule: string;
    niveau: string | null;
    specialite: string | null;
    etablissement: string | null;
    anneeObtention: number | null;
    pieceFournie: boolean;
    statut: 'en_attente' | 'valide' | 'refuse';
    statutLibelle: string;
    soumisParLAgent: boolean;
    motifRefus: string | null;
}

interface Contrat {
    id: number;
    userId: number | null;
    employeurId: number;
    employeur: string | null;
    type: string;
    typeLibelle: string;
    poste: string | null;
    dateDebut: string | null;
    dateFin: string | null;
    quotite: number;
    profilId: number | null;
    profil: string | null;
    echelonId: number | null;
    echelon: string | null;
    salaireBase: number;
    statut: string;
    motifFin: string | null;
    observations: string | null;
}

interface Evenement {
    id: number;
    userId: number | null;
    date: string | null;
    type: string;
    typeLibelle: string;
    libelle: string;
    details: string | null;
    employeur: string | null;
    contratId: number | null;
}

interface Document {
    id: number;
    type: string;
    typeLibelle: string;
    libelle: string;
    nomOrigine: string;
    statut: 'en_attente' | 'valide' | 'refuse';
    statutLibelle: string;
    soumisParLAgent: boolean;
    motifRefus: string | null;
    extension: string;
    poids: string;
    note: string | null;
    deposePar: string | null;
    deposeLe: string | null;
    /** Le fichier a disparu du disque : la ligne reste, le lien non. */
    manquant: boolean;
}

interface BulletinLigne {
    id: number;
    periode: string;
    employeur: string | null;
    salaireNet: number;
    statut: string;
}

/** La présence d'un mois, vue depuis la fiche (ControlePresenceController::pourLaFiche). */
interface PresenceFiche {
    mois: string;
    moisLibelle: string;
    jours: JourPresence[];
    synthese: SynthesePresence;
    horaire: Horaire & { propre: boolean };
    identifiants: { numeroPointeuse: string | null; numeroCarte: string | null; numeroDeduit: string; horaireId: number | null };
    horaires: { id: number; nom: string }[];
    justifications: { id: number; typeLibelle: string; du: string; au: string; statutLibelle: string; motif: string | null }[];
}

interface Props {
    agent: Agent;
    presence: PresenceFiche;
    diplomes: Diplome[];
    contrats: Contrat[];
    evenements: Evenement[];
    documents: Document[];
    bulletins: BulletinLigne[];
    referentiels: {
        employeurs: { id: number; sigle: string; nom: string; posteDeclare: string | null; rattachement: boolean }[];
        profils: { id: number; nom: string; echelon: string | null; salaireBase: number }[];
        types: Record<string, string>;
        evenements: Record<string, string>;
        niveaux: string[];
        documents: Record<string, string>;
    };
    peutGerer: boolean;
}

const SITUATIONS: Record<string, string> = {
    celibataire: 'Célibataire',
    marie: 'Marié(e)',
    divorce: 'Divorcé(e)',
    veuf: 'Veuf / veuve',
};

function dateCourte(valeur: string | null): string {
    if (!valeur) return '—';

    const [annee, mois, jour] = valeur.split('-');

    return `${jour}/${mois}/${annee}`;
}

/** Ce que porte le formulaire du dossier : identité du portail et fiche RH. */
interface SaisieDossier {
    name: string;
    lastname: string;
    matricule: string;
    email: string;
    phone: string;
    poste: string;
    avatar_file: File | null;
    avatar_cadrage: string | null;
    remove_avatar: boolean;
    date_naissance: string;
    lieu_naissance: string;
    situation_familiale: string;
    enfants: number;
    cni: string;
    numero_cnps: string;
    adresse: string;
    urgence_nom: string;
    urgence_telephone: string;
    observations: string;
}

/** Ligne libellé / valeur du dossier administratif. */
function Info({ libelle, valeur }: { libelle: string; valeur: string | number | null }) {
    return (
        <div>
            <p className="text-[11px] uppercase tracking-wide text-ink-400">{libelle}</p>
            <p className="mt-0.5 text-sm text-ink-900 dark:text-white">{valeur === null || valeur === '' ? '—' : valeur}</p>
        </div>
    );
}

export default function FicheAgent({
    agent,
    diplomes,
    contrats,
    evenements,
    documents,
    bulletins,
    referentiels,
    presence,
    peutGerer,
}: Props) {
    const [onglet, setOnglet] = useState<
        'dossier' | 'diplomes' | 'contrats' | 'carriere' | 'documents' | 'bulletins' | 'presence'
    >(() => (typeof window !== 'undefined' && new URLSearchParams(window.location.search).has('presence') ? 'presence' : 'dossier'));

    const onglets = [
        { cle: 'dossier', libelle: 'Dossier', icon: 'user', compte: null },
        { cle: 'diplomes', libelle: 'Diplômes', icon: 'award', compte: diplomes.length },
        { cle: 'contrats', libelle: 'Contrats', icon: 'briefcase', compte: contrats.length },
        { cle: 'carriere', libelle: 'Carrière', icon: 'layers', compte: evenements.length },
        { cle: 'documents', libelle: 'Documents', icon: 'document', compte: documents.length },
        { cle: 'bulletins', libelle: 'Bulletins', icon: 'wallet', compte: bulletins.length },
        { cle: 'presence', libelle: 'Présence', icon: 'clock', compte: null },
    ] as const;

    return (
        <PersonnelLayout title={agent.nom ?? 'Dossier'} peutGerer={peutGerer}>
                <Link
                href={routes.personnel.agents}
                className="inline-flex items-center gap-1.5 text-sm text-ink-500 transition hover:text-ink-900 dark:text-ink-400 dark:hover:text-white"
            >
                <Icon name="chevron-right" className="h-4 w-4 rotate-180" />
                Retour au personnel
            </Link>

            <Card className="p-6">
                <div className="flex flex-wrap items-start gap-5">
                    <Avatar
                        url={agent.photoUrl}
                        cadrage={agent.photoCadrage}
                        initials={agent.initiales ?? '?'}
                        className="h-16 w-16 text-lg"
                    />
                    <div className="min-w-0 flex-1">
                        <h1 className="text-xl font-semibold text-ink-900 dark:text-white">{agent.nom}</h1>
                        <p className="mt-0.5 text-sm text-ink-500 dark:text-ink-400">
                            {agent.matricule ?? 'sans matricule'}
                            {agent.employeurRetenu && ` · ${agent.employeurRetenu.sigle}`}
                            {agent.anciennete !== null && ` · ${agent.anciennete} an(s) dans le groupe`}
                        </p>

                        {peutGerer && <Rattachement agent={agent} />}
                        <div className="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-ink-600 dark:text-ink-300">
                            {agent.email && (
                                <span className="inline-flex items-center gap-1.5">
                                    <Icon name="mail" className="h-3.5 w-3.5 text-ink-400" />
                                    {agent.email}
                                </span>
                            )}
                            {agent.telephone && (
                                <span className="inline-flex items-center gap-1.5">
                                    <Icon name="phone" className="h-3.5 w-3.5 text-ink-400" />
                                    {agent.telephone}
                                </span>
                            )}
                        </div>
                    </div>
                </div>

                <nav className="mt-6 flex flex-wrap gap-1 border-t border-ink-100 pt-4 dark:border-white/5">
                    {onglets.map((item) => (
                        <button
                            key={item.cle}
                            type="button"
                            onClick={() => setOnglet(item.cle)}
                            className={cn(
                                'inline-flex items-center gap-2 rounded-xl px-3.5 py-2 text-sm font-medium transition',
                                onglet === item.cle
                                    ? 'bg-teal-600 text-white'
                                    : 'text-ink-600 hover:bg-ink-50 dark:text-ink-300 dark:hover:bg-white/5',
                            )}
                        >
                            <Icon name={item.icon} className="h-4 w-4" />
                            {item.libelle}
                            {item.compte !== null && item.compte > 0 && (
                                <span
                                    className={cn(
                                        'rounded-full px-1.5 text-[11px]',
                                        onglet === item.cle ? 'bg-white/20' : 'bg-ink-100 dark:bg-white/10',
                                    )}
                                >
                                    {item.compte}
                                </span>
                            )}
                        </button>
                    ))}
                </nav>
            </Card>

            {onglet === 'dossier' && <Dossier agent={agent} peutGerer={peutGerer} />}
            {onglet === 'diplomes' && <Diplomes agent={agent} diplomes={diplomes} niveaux={referentiels.niveaux} peutGerer={peutGerer} />}
            {onglet === 'contrats' && <Contrats agent={agent} contrats={contrats} referentiels={referentiels} peutGerer={peutGerer} />}
            {onglet === 'carriere' && (
                <Carriere agent={agent} evenements={evenements} contrats={contrats} types={referentiels.evenements} peutGerer={peutGerer} />
            )}
                {onglet === 'documents' && (
                    <Documents
                        agent={agent}
                        documents={documents}
                        types={referentiels.documents}
                        peutGerer={peutGerer}
                    />
                )}
                {onglet === 'bulletins' && <Bulletins bulletins={bulletins} />}
                {onglet === 'presence' && <Presence agent={agent} presence={presence} peutGerer={peutGerer} />}
        </PersonnelLayout>
    );
}

// ------------------------------------------------------------------ dossier

/**
 * Le rattachement : à quel employeur cette personne appartient.
 *
 * Un seul institut, il se déduit et le sélecteur ne sert qu'à le forcer
 * ailleurs. Deux instituts, la déduction serait un coup de dés : la RH
 * tranche, et tant qu'elle ne l'a pas fait, l'avertissement reste affiché.
 */
function Rattachement({ agent }: { agent: Agent }) {
    const formulaire = useForm({ employeur_id: agent.employeurChoisi ? String(agent.employeurChoisi) : '' });

    const enregistrer = (valeur: string) => {
        formulaire.setData('employeur_id', valeur);
        // setData ne s'applique qu'au rendu suivant : on envoie la valeur lue.
        formulaire.transform((donnees) => ({ ...donnees, employeur_id: valeur }));
        formulaire.put(routes.personnel.rattachement(agent.userId), { preserveScroll: true });
    };

    if (agent.employeursPossibles.length === 0) {
        return null;
    }

    return (
        <div className="mt-3">
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs text-ink-500 dark:text-ink-400">Employeur</span>

                <Select
                    value={formulaire.data.employeur_id}
                    onChange={(event) => enregistrer(event.target.value)}
                    disabled={formulaire.processing}
                    className="w-auto py-1 text-xs"
                    aria-label="Employeur de rattachement"
                >
                    <option value="">
                        {agent.employeurDeduit ? `Automatique — ${agent.employeurDeduit}` : 'Automatique — à choisir'}
                    </option>
                    {agent.employeursPossibles.map((employeur) => (
                        <option key={employeur.id} value={employeur.id}>
                            {employeur.sigle} — {employeur.nom}
                        </option>
                    ))}
                </Select>
            </div>

            {agent.rattachementATrancher && (
                <p className="mt-1.5 inline-flex items-center gap-1.5 rounded-lg bg-amber-50 px-2 py-1 text-[11px] text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                    <Icon name="alert" className="h-3.5 w-3.5" />
                    Plusieurs entités sont possibles pour cette personne : choisissez son employeur.
                </p>
            )}
        </div>
    );
}

function Dossier({ agent, peutGerer }: { agent: Agent; peutGerer: boolean }) {
    const [edition, setEdition] = useState(false);
    const [apercu, setApercu] = useState<string | null>(agent.photoUrl);

    // Recadrer n'entame pas le fichier : on peut le refaire sur une photo
    // déjà en place, sans la remplacer.
    const [cadrage, setCadrage] = useState<Cadrage>(lireCadrage(agent.photoCadrage));
    const [cherche, setCherche] = useState(false);

    const formulaire = useForm<SaisieDossier>({
        // Identité : elle vit sur le compte du portail.
        name: agent.prenom ?? '',
        lastname: agent.nomFamille ?? '',
        matricule: agent.matricule ?? '',
        email: agent.email ?? '',
        phone: agent.telephone ?? '',
        poste: agent.poste ?? '',
        avatar_file: null,
        avatar_cadrage: pourEnvoi(lireCadrage(agent.photoCadrage)),
        remove_avatar: false,
        // Dossier administratif.
        date_naissance: agent.dateNaissance ?? '',
        lieu_naissance: agent.lieuNaissance ?? '',
        situation_familiale: agent.situationFamiliale ?? '',
        enfants: agent.enfants ?? 0,
        cni: agent.cni ?? '',
        numero_cnps: agent.numeroCnps ?? '',
        adresse: agent.adresse ?? '',
        urgence_nom: agent.urgenceNom ?? '',
        urgence_telephone: agent.urgenceTelephone ?? '',
        observations: agent.observations ?? '',
    });

    /**
     * Propose le prochain numéro libre. Le matricule ne se change en principe
     * pas : on demande confirmation quand il y en a déjà un.
     */
    const genererMatricule = async () => {
        const actuel = formulaire.data.matricule.trim();

        if (
            actuel !== '' &&
            !confirm(
                `Cette personne porte déjà le matricule ${actuel}.\n\n` +
                    'Un matricule ne se change pas : il suit la personne toute sa carrière, ' +
                    'et son ancien numéro ne sera jamais réattribué. Le remplacer quand même ?',
            )
        ) {
            return;
        }

        setCherche(true);

        try {
            const reponse = await fetch(routes.personnel.matriculeProchain, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const donnees = (await reponse.json()) as { matricule: string };

            formulaire.setData('matricule', donnees.matricule);
        } finally {
            setCherche(false);
        }
    };

    const enregistrer = (event: FormEvent) => {
        event.preventDefault();

        // La photo voyage en multipart : Inertia passe par POST + _method.
        router.post(
            routes.personnel.agent(agent.userId),
            { ...formulaire.data, _method: 'put' },
            { forceFormData: true, preserveScroll: true, onSuccess: () => setEdition(false) },
        );
    };

    if (!edition) {
        return (
            <Card className="p-6">
                <div className="flex items-start justify-between gap-4">
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Dossier administratif</h2>
                    {peutGerer && (
                        <Bouton variante="secondaire" icon="pencil" onClick={() => setEdition(true)}>
                            Modifier
                        </Bouton>
                    )}
                </div>

                <div className="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                    <Info libelle="Date de naissance" valeur={dateCourte(agent.dateNaissance)} />
                    <Info libelle="Lieu de naissance" valeur={agent.lieuNaissance} />
                    <Info libelle="Situation familiale" valeur={agent.situationFamiliale ? SITUATIONS[agent.situationFamiliale] : null} />
                    <Info libelle="Enfants à charge" valeur={agent.enfants} />
                    <Info libelle="CNI" valeur={agent.cni} />
                    <Info libelle="N° CNPS" valeur={agent.numeroCnps} />
                    <Info libelle="Adresse" valeur={agent.adresse} />
                    <Info libelle="Personne à prévenir" valeur={agent.urgenceNom} />
                    <Info libelle="Téléphone d'urgence" valeur={agent.urgenceTelephone} />
                </div>

                {agent.observations && (
                    <div className="mt-5 rounded-xl bg-ink-50 p-4 text-sm text-ink-700 dark:bg-white/5 dark:text-ink-200">
                        {agent.observations}
                    </div>
                )}
            </Card>
        );
    }

    return (
        <Card className="p-6">
            <form onSubmit={enregistrer} className="space-y-5">
                <ErrorSummary errors={formulaire.errors} title="Corrigez ces points" />

                <h2 className="text-[11px] font-semibold uppercase tracking-[0.12em] text-ink-400">Identité</h2>

                <div className="flex flex-wrap items-start gap-6">
                    <PhotoField
                        preview={apercu}
                        initials={agent.initiales ?? '?'}
                        error={formulaire.errors.avatar_file}
                        cadrage={cadrage}
                        onCadrage={(valeur) => {
                            setCadrage(valeur);
                            formulaire.setData('avatar_cadrage', pourEnvoi(valeur));
                        }}
                        onPick={(fichier) => {
                            formulaire.setData((actuel) => ({ ...actuel, avatar_file: fichier, remove_avatar: false }));
                            setApercu(URL.createObjectURL(fichier));
                        }}
                        onDrop={() => {
                            formulaire.setData((actuel) => ({ ...actuel, avatar_file: null, remove_avatar: true }));
                            setApercu(null);
                        }}
                    />

                    <div className="grid min-w-[260px] flex-1 gap-4 sm:grid-cols-2">
                        <Champ libelle="Prénom" erreur={formulaire.errors.name}>
                            <Input
                                value={formulaire.data.name}
                                onChange={(event) => formulaire.setData('name', event.target.value)}
                                maxLength={80}
                                required
                            />
                        </Champ>
                        <Champ libelle="Nom de famille" erreur={formulaire.errors.lastname}>
                            <Input
                                value={formulaire.data.lastname}
                                onChange={(event) => formulaire.setData('lastname', event.target.value)}
                                maxLength={80}
                            />
                        </Champ>
                        <Champ
                            libelle="Matricule"
                            erreur={formulaire.errors.matricule}
                            aide="Unique dans tout le groupe. « Générer » propose le prochain numéro libre."
                        >
                            <div className="flex gap-2">
                                <Input
                                    value={formulaire.data.matricule}
                                    onChange={(event) => formulaire.setData('matricule', event.target.value)}
                                    maxLength={40}
                                    className="font-mono text-[13px]"
                                    placeholder="LM-260147"
                                />
                                <Bouton
                                    type="button"
                                    variante="secondaire"
                                    icon="refresh"
                                    onClick={genererMatricule}
                                    disabled={cherche}
                                    className="shrink-0"
                                >
                                    {cherche ? '…' : formulaire.data.matricule.trim() ? 'Remplacer' : 'Générer'}
                                </Bouton>
                            </div>
                        </Champ>
                        <Champ libelle="Poste" erreur={formulaire.errors.poste}>
                            <Input
                                value={formulaire.data.poste}
                                onChange={(event) => formulaire.setData('poste', event.target.value)}
                                maxLength={120}
                            />
                        </Champ>
                        <Champ
                            libelle="Adresse professionnelle"
                            erreur={formulaire.errors.email}
                            aide="C'est aussi son identifiant de connexion au portail."
                        >
                            <Input
                                type="email"
                                value={formulaire.data.email}
                                onChange={(event) => formulaire.setData('email', event.target.value)}
                                maxLength={150}
                            />
                        </Champ>
                        <Champ libelle="Téléphone" erreur={formulaire.errors.phone}>
                            <Input
                                value={formulaire.data.phone}
                                onChange={(event) => formulaire.setData('phone', event.target.value)}
                                maxLength={40}
                            />
                        </Champ>
                    </div>
                </div>

                <h2 className="border-t border-ink-100 pt-4 text-[11px] font-semibold uppercase tracking-[0.12em] text-ink-400 dark:border-white/5">
                    Dossier administratif
                </h2>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <Champ libelle="Date de naissance" erreur={formulaire.errors.date_naissance}>
                        <Input
                            type="date"
                            value={formulaire.data.date_naissance}
                            onChange={(event) => formulaire.setData('date_naissance', event.target.value)}
                        />
                    </Champ>
                    <Champ libelle="Lieu de naissance" erreur={formulaire.errors.lieu_naissance}>
                        <Input value={formulaire.data.lieu_naissance} onChange={(event) => formulaire.setData('lieu_naissance', event.target.value)} />
                    </Champ>
                    <Champ libelle="Situation familiale" erreur={formulaire.errors.situation_familiale}>
                        <Select
                            value={formulaire.data.situation_familiale}
                            onChange={(event) => formulaire.setData('situation_familiale', event.target.value)}
                        >
                            <option value="">—</option>
                            {Object.entries(SITUATIONS).map(([cle, libelle]) => (
                                <option key={cle} value={cle}>
                                    {libelle}
                                </option>
                            ))}
                        </Select>
                    </Champ>
                    <Champ libelle="Enfants à charge" erreur={formulaire.errors.enfants}>
                        <Input
                            type="number"
                            min={0}
                            max={30}
                            value={formulaire.data.enfants}
                            onChange={(event) => formulaire.setData('enfants', Number(event.target.value))}
                        />
                    </Champ>
                    <Champ libelle="CNI" erreur={formulaire.errors.cni}>
                        <Input value={formulaire.data.cni} onChange={(event) => formulaire.setData('cni', event.target.value)} />
                    </Champ>
                    <Champ libelle="N° CNPS" erreur={formulaire.errors.numero_cnps}>
                        <Input value={formulaire.data.numero_cnps} onChange={(event) => formulaire.setData('numero_cnps', event.target.value)} />
                    </Champ>
                    <Champ libelle="Adresse" erreur={formulaire.errors.adresse} className="sm:col-span-2">
                        <Input value={formulaire.data.adresse} onChange={(event) => formulaire.setData('adresse', event.target.value)} />
                    </Champ>
                    <Champ libelle="Personne à prévenir" erreur={formulaire.errors.urgence_nom}>
                        <Input value={formulaire.data.urgence_nom} onChange={(event) => formulaire.setData('urgence_nom', event.target.value)} />
                    </Champ>
                    <Champ libelle="Téléphone d'urgence" erreur={formulaire.errors.urgence_telephone}>
                        <Input
                            value={formulaire.data.urgence_telephone}
                            onChange={(event) => formulaire.setData('urgence_telephone', event.target.value)}
                        />
                    </Champ>
                </div>

                <Champ libelle="Observations" erreur={formulaire.errors.observations}>
                    <Textarea
                        rows={3}
                        value={formulaire.data.observations}
                        onChange={(event) => formulaire.setData('observations', event.target.value)}
                    />
                </Champ>

                <div className="flex justify-end gap-2">
                    <Bouton type="button" variante="secondaire" onClick={() => setEdition(false)}>
                        Annuler
                    </Bouton>
                    <Bouton type="submit" icon="check" disabled={formulaire.processing}>
                        {formulaire.processing ? 'Enregistrement…' : 'Enregistrer'}
                    </Bouton>
                </div>
            </form>
        </Card>
    );
}

// ----------------------------------------------------------------- diplomes

function Diplomes({ agent, diplomes, niveaux, peutGerer }: { agent: Agent; diplomes: Diplome[]; niveaux: string[]; peutGerer: boolean }) {
    const [ouvert, setOuvert] = useState(false);
    const [edite, setEdite] = useState<Diplome | null>(null);

    const vide = {
        intitule: '',
        niveau: '',
        specialite: '',
        etablissement: '',
        annee_obtention: '',
        piece_fournie: false as boolean,
    };

    const formulaire = useForm(vide);

    const ouvrir = (diplome: Diplome | null) => {
        setEdite(diplome);
        formulaire.clearErrors();
        formulaire.setData(
            diplome
                ? {
                      intitule: diplome.intitule,
                      niveau: diplome.niveau ?? '',
                      specialite: diplome.specialite ?? '',
                      etablissement: diplome.etablissement ?? '',
                      annee_obtention: diplome.anneeObtention ? String(diplome.anneeObtention) : '',
                      piece_fournie: diplome.pieceFournie,
                  }
                : vide,
        );
        setOuvert(true);
    };

    const enregistrer = (event: FormEvent) => {
        event.preventDefault();

        const apres = {
            onSuccess: () => {
                setOuvert(false);
                formulaire.reset();
            },
        };

        edite ? formulaire.put(routes.personnel.diplome(edite.id), apres) : formulaire.post(routes.personnel.diplomes(agent.userId), apres);
    };

    const supprimer = (diplome: Diplome) => {
        if (confirm(`Supprimer « ${diplome.intitule} » ?`)) {
            formulaire.delete(routes.personnel.diplome(diplome.id), { preserveScroll: true });
        }
    };

    return (
        <Card className="p-6">
            <div className="flex items-start justify-between gap-4">
                <div>
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Diplômes et qualifications</h2>
                    <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">Du plus récent au plus ancien.</p>
                </div>
                {peutGerer && (
                    <Bouton icon="plus" onClick={() => ouvrir(null)}>
                        Ajouter
                    </Bouton>
                )}
            </div>

            <div className="mt-5">
                {diplomes.length === 0 ? (
                    <Vide message="Aucun diplôme enregistré." icon="award" />
                ) : (
                    <Tableau entetes={['Intitulé', 'Niveau', 'Établissement', 'Année', 'Pièce', peutGerer ? '' : null].filter((e) => e !== null)}>
                        {diplomes.map((diplome) => (
                            <tr key={diplome.id}>
                                <td className="px-3 py-2.5">
                                    <p className="font-medium text-ink-900 dark:text-white">{diplome.intitule}</p>
                                    {diplome.specialite && <p className="text-xs text-ink-500 dark:text-ink-400">{diplome.specialite}</p>}
                                </td>
                                <td className="px-3 py-2.5 text-ink-600 dark:text-ink-300">{diplome.niveau ?? '—'}</td>
                                <td className="px-3 py-2.5 text-ink-600 dark:text-ink-300">{diplome.etablissement ?? '—'}</td>
                                <td className="px-3 py-2.5 tabular-nums text-ink-600 dark:text-ink-300">{diplome.anneeObtention ?? '—'}</td>
                                <td className="px-3 py-2.5">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {diplome.pieceFournie ? (
                                            <span className="inline-flex items-center gap-1 text-xs font-medium text-emerald-700 dark:text-emerald-300">
                                                <Icon name="check" className="h-3.5 w-3.5" /> fournie
                                            </span>
                                        ) : (
                                            <span className="text-xs text-amber-700 dark:text-amber-300">à réclamer</span>
                                        )}

                                        <Decision genre="diplome" piece={diplome} peutGerer={peutGerer} />
                                    </div>
                                    {diplome.motifRefus && (
                                        <p className="mt-0.5 text-[11px] text-red-600">Motif : {diplome.motifRefus}</p>
                                    )}
                                </td>
                                {peutGerer && (
                                    <td className="px-3 py-2.5">
                                        <div className="flex justify-end gap-1">
                                            <button
                                                type="button"
                                                onClick={() => ouvrir(diplome)}
                                                className="rounded-lg p-1.5 text-ink-400 transition hover:bg-ink-100 hover:text-ink-700 dark:hover:bg-white/10"
                                                aria-label="Modifier"
                                            >
                                                <Icon name="pencil" className="h-4 w-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => supprimer(diplome)}
                                                className="rounded-lg p-1.5 text-ink-400 transition hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                                aria-label="Supprimer"
                                            >
                                                <Icon name="trash" className="h-4 w-4" />
                                            </button>
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </Tableau>
                )}
            </div>

            <Modale titre={edite ? 'Modifier le diplôme' : 'Ajouter un diplôme'} ouverte={ouvert} onFermer={() => setOuvert(false)}>
                <form onSubmit={enregistrer} className="space-y-4">
                    <Champ libelle="Intitulé" erreur={formulaire.errors.intitule}>
                        <Input value={formulaire.data.intitule} onChange={(event) => formulaire.setData('intitule', event.target.value)} required />
                    </Champ>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Champ libelle="Niveau" erreur={formulaire.errors.niveau}>
                            <Select value={formulaire.data.niveau} onChange={(event) => formulaire.setData('niveau', event.target.value)}>
                                <option value="">—</option>
                                {niveaux.map((niveau) => (
                                    <option key={niveau} value={niveau}>
                                        {niveau}
                                    </option>
                                ))}
                            </Select>
                        </Champ>
                        <Champ libelle="Année d'obtention" erreur={formulaire.errors.annee_obtention}>
                            <Input
                                type="number"
                                min={1950}
                                max={new Date().getFullYear() + 1}
                                value={formulaire.data.annee_obtention}
                                onChange={(event) => formulaire.setData('annee_obtention', event.target.value)}
                            />
                        </Champ>
                        <Champ libelle="Spécialité" erreur={formulaire.errors.specialite}>
                            <Input value={formulaire.data.specialite} onChange={(event) => formulaire.setData('specialite', event.target.value)} />
                        </Champ>
                        <Champ libelle="Établissement" erreur={formulaire.errors.etablissement}>
                            <Input
                                value={formulaire.data.etablissement}
                                onChange={(event) => formulaire.setData('etablissement', event.target.value)}
                            />
                        </Champ>
                    </div>

                    <label className="flex items-center gap-2 text-sm text-ink-700 dark:text-ink-200">
                        <input
                            type="checkbox"
                            checked={formulaire.data.piece_fournie}
                            onChange={(event) => formulaire.setData('piece_fournie', event.target.checked)}
                            className="h-4 w-4 rounded border-ink-300 text-teal-600 focus:ring-teal-500"
                        />
                        La copie du diplôme est au dossier
                    </label>

                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setOuvert(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={formulaire.processing}>
                            {formulaire.processing ? 'Enregistrement…' : 'Enregistrer'}
                        </Bouton>
                    </div>
                </form>
            </Modale>
        </Card>
    );
}

// ----------------------------------------------------------------- contrats

function Contrats({
    agent,
    contrats,
    referentiels,
    peutGerer,
}: {
    agent: Agent;
    contrats: Contrat[];
    referentiels: Props['referentiels'];
    peutGerer: boolean;
}) {
    const [ouvert, setOuvert] = useState(false);
    const [edite, setEdite] = useState<Contrat | null>(null);

    /** Ce que la personne a déclaré, pour l'institut choisi ou à défaut. */
    const posteDeclare = (employeurId: string) =>
        referentiels.employeurs.find((e) => String(e.id) === employeurId)?.posteDeclare ?? agent.poste ?? '';

    /** L'employeur de rattachement, proposé d'office pour un nouveau contrat. */
    const rattachement = referentiels.employeurs.find((e) => e.rattachement);

    const vide = {
        employeur_id: rattachement ? String(rattachement.id) : '',
        type: 'cdi',
        poste: posteDeclare(rattachement ? String(rattachement.id) : ''),
        date_debut: '',
        date_fin: '',
        quotite: 100,
        profil_salaire_id: '',
        echelon_id: '',
        statut: 'actif',
        motif_fin: '',
        observations: '',
    };

    const formulaire = useForm(vide);

    const ouvrir = (contrat: Contrat | null) => {
        setEdite(contrat);
        formulaire.clearErrors();
        formulaire.setData(
            contrat
                ? {
                      employeur_id: String(contrat.employeurId),
                      type: contrat.type,
                      poste: contrat.poste ?? '',
                      date_debut: contrat.dateDebut ?? '',
                      date_fin: contrat.dateFin ?? '',
                      quotite: contrat.quotite,
                      profil_salaire_id: contrat.profilId ? String(contrat.profilId) : '',
                      echelon_id: contrat.echelonId ? String(contrat.echelonId) : '',
                      statut: contrat.statut,
                      motif_fin: contrat.motifFin ?? '',
                      observations: contrat.observations ?? '',
                  }
                : vide,
        );
        setOuvert(true);
    };

    const enregistrer = (event: FormEvent) => {
        event.preventDefault();

        const apres = {
            onSuccess: () => {
                setOuvert(false);
                formulaire.reset();
            },
        };

        edite ? formulaire.put(routes.personnel.contrat(edite.id), apres) : formulaire.post(routes.personnel.contrats(agent.userId), apres);
    };

    const supprimer = (contrat: Contrat) => {
        if (confirm('Supprimer ce contrat ? Un contrat qui a déjà produit des bulletins doit être terminé, pas supprimé.')) {
            formulaire.delete(routes.personnel.contrat(contrat.id), { preserveScroll: true });
        }
    };

    const profilChoisi = referentiels.profils.find((profil) => String(profil.id) === formulaire.data.profil_salaire_id);

    return (
        <Card className="p-6">
            <div className="flex items-start justify-between gap-4">
                <div>
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Contrats</h2>
                    <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                        Un contrat par employeur : c'est lui qui porte le poste et la rémunération.
                    </p>
                </div>
                {peutGerer && (
                    <Bouton icon="plus" onClick={() => ouvrir(null)}>
                        Nouveau contrat
                    </Bouton>
                )}
            </div>

            <div className="mt-5 space-y-3">
                {contrats.length === 0 && <Vide message="Aucun contrat enregistré." icon="briefcase" />}

                {contrats.map((contrat) => (
                    <div key={contrat.id} className="rounded-xl border border-ink-200 p-4 dark:border-white/10">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="text-sm font-semibold text-ink-900 dark:text-white">
                                        {contrat.poste || <span className="italic text-ink-400">Poste à préciser</span>}
                                    </p>
                                    <Statut valeur={contrat.statut} />
                                </div>
                                <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                                    {contrat.employeur} · {contrat.typeLibelle} · du {dateCourte(contrat.dateDebut)}
                                    {contrat.dateFin ? ` au ${dateCourte(contrat.dateFin)}` : ' (sans terme)'}
                                </p>
                            </div>

                            <div className="flex items-center gap-1">
                                {/*
                                  * Le bulletin que ce contrat produirait, des
                                  * qu'un profil lui donne une base : il fallait
                                  * jusqu'ici generer la paie du mois pour le voir.
                                  */}
                                {contrat.salaireBase > 0 && (
                                    <a
                                        href={routes.personnel.contratBulletin(contrat.id)}
                                        target="_blank"
                                        rel="noopener"
                                        title="Voir le bulletin que ce contrat produirait"
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-ink-200 px-2.5 py-1.5 text-xs font-medium text-ink-600 transition hover:bg-ink-50 dark:border-white/10 dark:text-ink-300 dark:hover:bg-white/5"
                                    >
                                        <Icon name="wallet" className="h-3.5 w-3.5" />
                                        Aperçu du bulletin
                                    </a>
                                )}

                                {peutGerer && (
                                    <>
                                    <button
                                        type="button"
                                        onClick={() => ouvrir(contrat)}
                                        className="rounded-lg p-1.5 text-ink-400 transition hover:bg-ink-100 hover:text-ink-700 dark:hover:bg-white/10"
                                        aria-label="Modifier"
                                    >
                                        <Icon name="pencil" className="h-4 w-4" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => supprimer(contrat)}
                                        className="rounded-lg p-1.5 text-ink-400 transition hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                        aria-label="Supprimer"
                                    >
                                        <Icon name="trash" className="h-4 w-4" />
                                    </button>
                                    </>
                                )}
                            </div>
                        </div>

                        <div className="mt-3 grid gap-4 border-t border-ink-100 pt-3 sm:grid-cols-4 dark:border-white/5">
                            <Info libelle="Profil" valeur={contrat.profil} />
                            <Info libelle="Échelon" valeur={contrat.echelon} />
                            <Info libelle="Quotité" valeur={`${contrat.quotite} %`} />
                            <Info libelle="Salaire de base" valeur={fcfa(contrat.salaireBase)} />
                        </div>

                        {contrat.motifFin && (
                            <p className="mt-3 text-xs text-ink-500 dark:text-ink-400">Motif de fin : {contrat.motifFin}</p>
                        )}
                    </div>
                ))}
            </div>

            <Modale titre={edite ? 'Modifier le contrat' : 'Nouveau contrat'} ouverte={ouvert} onFermer={() => setOuvert(false)} large>
                <form onSubmit={enregistrer} className="space-y-4">
                    <ErrorSummary errors={formulaire.errors} title="Corrigez ces points" />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Champ libelle="Employeur" erreur={formulaire.errors.employeur_id}>
                            <Select
                                value={formulaire.data.employeur_id}
                                onChange={(event) => {
                                    const choisi = event.target.value;
                                    formulaire.setData('employeur_id', choisi);

                                    // Le poste suit l'institut choisi, sauf
                                    // s'il a déjà été écrit à la main.
                                    const suggestions = referentiels.employeurs
                                        .map((e) => e.posteDeclare ?? '')
                                        .concat(agent.poste ?? '', '');

                                    if (suggestions.includes(formulaire.data.poste.trim())) {
                                        formulaire.setData('poste', posteDeclare(choisi));
                                    }
                                }}
                                required
                            >
                                <option value="">Choisir…</option>
                                {referentiels.employeurs.map((employeur) => (
                                    <option key={employeur.id} value={employeur.id}>
                                        {employeur.sigle} — {employeur.nom}
                                    </option>
                                ))}
                            </Select>
                        </Champ>

                        <Champ libelle="Nature" erreur={formulaire.errors.type}>
                            <Select value={formulaire.data.type} onChange={(event) => formulaire.setData('type', event.target.value)}>
                                {Object.entries(referentiels.types).map(([cle, libelle]) => (
                                    <option key={cle} value={cle}>
                                        {libelle}
                                    </option>
                                ))}
                            </Select>
                        </Champ>

                        <Champ
                            libelle="Poste (facultatif)"
                            erreur={formulaire.errors.poste}
                            aide="Repris de ce que la personne a déclaré à l'inscription. Modifiable, ou laissé vide."
                            className="sm:col-span-2"
                        >
                            <Input
                                value={formulaire.data.poste}
                                onChange={(event) => formulaire.setData('poste', event.target.value)}
                                placeholder="À préciser plus tard"
                            />
                        </Champ>

                        <Champ
                            libelle="Début (facultatif)"
                            erreur={formulaire.errors.date_debut}
                            aide="Laissée vide, le contrat est réputé courir depuis toujours."
                        >
                            <Input
                                type="date"
                                value={formulaire.data.date_debut}
                                onChange={(event) => formulaire.setData('date_debut', event.target.value)}
                            />
                        </Champ>

                        <Champ libelle="Fin" erreur={formulaire.errors.date_fin} aide="À laisser vide pour un CDI.">
                            <Input
                                type="date"
                                value={formulaire.data.date_fin}
                                onChange={(event) => formulaire.setData('date_fin', event.target.value)}
                            />
                        </Champ>

                        <Champ libelle="Profil de salaire" erreur={formulaire.errors.profil_salaire_id}>
                            <Select
                                value={formulaire.data.profil_salaire_id}
                                onChange={(event) => formulaire.setData('profil_salaire_id', event.target.value)}
                            >
                                <option value="">Aucun</option>
                                {referentiels.profils.map((profil) => (
                                    <option key={profil.id} value={profil.id}>
                                        {profil.nom}
                                        {profil.echelon ? ` — ${profil.echelon}` : ''}
                                    </option>
                                ))}
                            </Select>
                        </Champ>

                        <Champ
                            libelle="Quotité (%)"
                            erreur={formulaire.errors.quotite}
                            aide={
                                profilChoisi
                                    ? `Base du profil : ${fcfa((profilChoisi.salaireBase * Number(formulaire.data.quotite || 0)) / 100)}`
                                    : undefined
                            }
                        >
                            <Input
                                type="number"
                                min={1}
                                max={100}
                                value={formulaire.data.quotite}
                                onChange={(event) => formulaire.setData('quotite', Number(event.target.value))}
                                required
                            />
                        </Champ>

                        <Champ libelle="Statut" erreur={formulaire.errors.statut}>
                            <Select value={formulaire.data.statut} onChange={(event) => formulaire.setData('statut', event.target.value)}>
                                <option value="actif">Actif</option>
                                <option value="suspendu">Suspendu</option>
                                <option value="termine">Terminé</option>
                            </Select>
                        </Champ>

                        {formulaire.data.statut === 'termine' && (
                            <Champ libelle="Motif de fin" erreur={formulaire.errors.motif_fin}>
                                <Input value={formulaire.data.motif_fin} onChange={(event) => formulaire.setData('motif_fin', event.target.value)} />
                            </Champ>
                        )}
                    </div>

                    <Champ libelle="Observations" erreur={formulaire.errors.observations}>
                        <Textarea
                            rows={2}
                            value={formulaire.data.observations}
                            onChange={(event) => formulaire.setData('observations', event.target.value)}
                        />
                    </Champ>

                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setOuvert(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={formulaire.processing}>
                            {formulaire.processing ? 'Enregistrement…' : 'Enregistrer'}
                        </Bouton>
                    </div>
                </form>
            </Modale>
        </Card>
    );
}

// ----------------------------------------------------------------- carriere

function Carriere({
    agent,
    evenements,
    contrats,
    types,
    peutGerer,
}: {
    agent: Agent;
    evenements: Evenement[];
    contrats: Contrat[];
    types: Record<string, string>;
    peutGerer: boolean;
}) {
    const [ouvert, setOuvert] = useState(false);

    const formulaire = useForm({
        contrat_id: '',
        date_evenement: new Date().toISOString().slice(0, 10),
        type: 'avancement',
        libelle: '',
        details: '',
    });

    const enregistrer = (event: FormEvent) => {
        event.preventDefault();
        formulaire.post(routes.personnel.carriere(agent.userId), {
            onSuccess: () => {
                setOuvert(false);
                formulaire.reset();
            },
        });
    };

    const supprimer = (evenement: Evenement) => {
        if (confirm('Retirer cet événement du dossier ?')) {
            formulaire.delete(routes.personnel.evenement(evenement.id), { preserveScroll: true });
        }
    };

    return (
        <Card className="p-6">
            <div className="flex items-start justify-between gap-4">
                <div>
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Carrière</h2>
                    <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                        Recrutements, avancements, affectations, formations et sanctions.
                    </p>
                </div>
                {peutGerer && (
                    <Bouton icon="plus" onClick={() => setOuvert(true)}>
                        Ajouter
                    </Bouton>
                )}
            </div>

            <div className="mt-5">
                {evenements.length === 0 ? (
                    <Vide message="Aucun événement enregistré." icon="layers" />
                ) : (
                    <ol className="relative space-y-4 border-l border-ink-200 pl-6 dark:border-white/10">
                        {evenements.map((evenement) => (
                            <li key={evenement.id} className="relative">
                                <span className="absolute -left-[1.85rem] top-1.5 h-2.5 w-2.5 rounded-full bg-teal-500 ring-4 ring-white dark:ring-ink-900" />
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="rounded-full bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-700 dark:bg-teal-500/15 dark:text-teal-300">
                                                {evenement.typeLibelle}
                                            </span>
                                            <span className="text-xs tabular-nums text-ink-400">{dateCourte(evenement.date)}</span>
                                            {evenement.employeur && <span className="text-xs text-ink-400">· {evenement.employeur}</span>}
                                        </div>
                                        <p className="mt-1 text-sm font-medium text-ink-900 dark:text-white">{evenement.libelle}</p>
                                        {evenement.details && (
                                            <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">{evenement.details}</p>
                                        )}
                                    </div>
                                    {peutGerer && (
                                        <button
                                            type="button"
                                            onClick={() => supprimer(evenement)}
                                            className="rounded-lg p-1.5 text-ink-400 transition hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                            aria-label="Supprimer"
                                        >
                                            <Icon name="trash" className="h-4 w-4" />
                                        </button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ol>
                )}
            </div>

            <Modale titre="Ajouter un événement" ouverte={ouvert} onFermer={() => setOuvert(false)}>
                <form onSubmit={enregistrer} className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Champ libelle="Type" erreur={formulaire.errors.type}>
                            <Select value={formulaire.data.type} onChange={(event) => formulaire.setData('type', event.target.value)}>
                                {Object.entries(types).map(([cle, libelle]) => (
                                    <option key={cle} value={cle}>
                                        {libelle}
                                    </option>
                                ))}
                            </Select>
                        </Champ>
                        <Champ libelle="Date" erreur={formulaire.errors.date_evenement}>
                            <Input
                                type="date"
                                value={formulaire.data.date_evenement}
                                onChange={(event) => formulaire.setData('date_evenement', event.target.value)}
                                required
                            />
                        </Champ>
                    </div>

                    <Champ libelle="Intitulé" erreur={formulaire.errors.libelle}>
                        <Input value={formulaire.data.libelle} onChange={(event) => formulaire.setData('libelle', event.target.value)} required />
                    </Champ>

                    <Champ libelle="Contrat concerné" erreur={formulaire.errors.contrat_id}>
                        <Select value={formulaire.data.contrat_id} onChange={(event) => formulaire.setData('contrat_id', event.target.value)}>
                            <option value="">Aucun en particulier</option>
                            {contrats.map((contrat) => (
                                <option key={contrat.id} value={contrat.id}>
                                    {contrat.employeur}
                                    {contrat.poste ? ` — ${contrat.poste}` : ''}
                                </option>
                            ))}
                        </Select>
                    </Champ>

                    <Champ libelle="Détails" erreur={formulaire.errors.details}>
                        <Textarea rows={3} value={formulaire.data.details} onChange={(event) => formulaire.setData('details', event.target.value)} />
                    </Champ>

                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setOuvert(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={formulaire.processing}>
                            {formulaire.processing ? 'Enregistrement…' : 'Enregistrer'}
                        </Bouton>
                    </div>
                </form>
            </Modale>
        </Card>
    );
}

// ---------------------------------------------------------------- documents

/** Teinte du badge d'extension : on reconnaît un PDF d'une photo. */
const TONS_FICHIER: Record<string, string> = {
    pdf: 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300',
    doc: 'bg-blue-100 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300',
    docx: 'bg-blue-100 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300',
    xls: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
    xlsx: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
};

/**
 * Trancher une pièce soumise par l'agent depuis « Mon profil ».
 *
 * Tant qu'elle attend, la RH valide ou refuse. Refusée, le motif saisi
 * s'affiche sur le profil de l'intéressé : il sait ce qu'on lui demande.
 */
function Decision({
    genre,
    piece,
    peutGerer,
}: {
    genre: 'diplome' | 'document';
    piece: { id: number; statut: string; statutLibelle: string; soumisParLAgent: boolean; motifRefus: string | null };
    peutGerer: boolean;
}) {
    const formulaire = useForm({ decision: 'valide', motif_refus: '' });

    const trancher = (decision: 'valide' | 'refuse') => {
        const motif = decision === 'refuse' ? (prompt('Motif du refus (visible par l’agent) :') ?? '').trim() : '';

        if (decision === 'refuse' && motif === '') return;

        formulaire.transform(() => ({ decision, motif_refus: motif }));
        formulaire.put(routes.personnel.trancherPiece(genre, piece.id), { preserveScroll: true });
    };

    // Ce que la RH a saisi elle-même ne porte aucune mention : c'est le cas
    // ordinaire, et l'annoter n'apprendrait rien.
    if (piece.statut === 'valide' && !piece.soumisParLAgent) return null;

    const tons: Record<string, string> = {
        en_attente: 'bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300',
        valide: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300',
        refuse: 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300',
    };

    return (
        <div className="flex shrink-0 items-center gap-1.5">
            <span className={cn('rounded-full px-2 py-0.5 text-[11px] font-medium', tons[piece.statut])}>
                {piece.statutLibelle}
            </span>

            {peutGerer && piece.statut === 'en_attente' && (
                <>
                    <button
                        type="button"
                        onClick={() => trancher('valide')}
                        disabled={formulaire.processing}
                        title="Valider cette pièce"
                        aria-label="Valider cette pièce"
                        className="rounded-lg p-1.5 text-ink-400 transition hover:bg-emerald-50 hover:text-emerald-700 dark:hover:bg-emerald-500/10"
                    >
                        <Icon name="check" className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={() => trancher('refuse')}
                        disabled={formulaire.processing}
                        title="Refuser cette pièce"
                        aria-label="Refuser cette pièce"
                        className="rounded-lg p-1.5 text-ink-400 transition hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                    >
                        <Icon name="close" className="h-4 w-4" />
                    </button>
                </>
            )}
        </div>
    );
}

function Documents({
    agent,
    documents,
    types,
    peutGerer,
}: {
    agent: Agent;
    documents: Document[];
    types: Record<string, string>;
    peutGerer: boolean;
}) {
    const [ouvert, setOuvert] = useState(false);

    const formulaire = useForm<{ type: string; libelle: string; note: string; fichier: File | null }>({
        type: 'cv',
        libelle: '',
        note: '',
        fichier: null,
    });

    const deposer = (event: FormEvent) => {
        event.preventDefault();
        formulaire.post(routes.personnel.documents(agent.userId), {
            forceFormData: true,
            onSuccess: () => {
                setOuvert(false);
                formulaire.reset();
            },
        });
    };

    const supprimer = (document: Document) => {
        if (confirm(`Retirer « ${document.libelle} » du dossier ? Le fichier sera supprimé.`)) {
            formulaire.delete(routes.personnel.document(document.id), { preserveScroll: true });
        }
    };

    // Les pièces se lisent par nature : CV d'un côté, diplômes de l'autre.
    const groupes = Object.entries(types)
        .map(([cle, libelle]) => ({ cle, libelle, pieces: documents.filter((d) => d.type === cle) }))
        .filter((groupe) => groupe.pieces.length > 0);

    return (
        <Card className="p-6">
            <div className="flex items-start justify-between gap-4">
                <div>
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Pièces du dossier</h2>
                    <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                        CV, contrat signé, diplômes et toute autre pièce. Les fichiers ne sont accessibles qu'aux
                        gestionnaires du dossier.
                    </p>
                </div>
                {peutGerer && (
                    <Bouton icon="plus" onClick={() => setOuvert(true)}>
                        Déposer
                    </Bouton>
                )}
            </div>

            <div className="mt-5 space-y-5">
                {documents.length === 0 && <Vide message="Aucune pièce au dossier." icon="document" />}

                {groupes.map((groupe) => (
                    <div key={groupe.cle}>
                        <p className="mb-2 text-[11px] font-semibold uppercase tracking-[0.12em] text-ink-400">
                            {groupe.libelle}
                        </p>

                        <div className="space-y-2">
                            {groupe.pieces.map((piece) => (
                                <div
                                    key={piece.id}
                                    className="flex flex-wrap items-center gap-3 rounded-xl border border-ink-200 px-4 py-2.5 dark:border-white/10"
                                >
                                    <span
                                        className={cn(
                                            'shrink-0 rounded-lg px-2 py-1 text-[10px] font-bold uppercase',
                                            TONS_FICHIER[piece.extension] ??
                                                'bg-ink-100 text-ink-600 dark:bg-white/10 dark:text-ink-300',
                                        )}
                                    >
                                        {piece.extension || '?'}
                                    </span>

                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium text-ink-900 dark:text-white">
                                            {piece.libelle}
                                        </p>
                                        <p className="truncate text-xs text-ink-500 dark:text-ink-400">
                                            {piece.nomOrigine} · {piece.poids}
                                            {piece.deposeLe && ` · déposé le ${piece.deposeLe}`}
                                            {piece.deposePar && ` par ${piece.deposePar}`}
                                        </p>
                                        {piece.note && (
                                            <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">{piece.note}</p>
                                        )}
                                    </div>

                                    {piece.manquant ? (
                                        <span className="shrink-0 text-xs font-medium text-amber-700 dark:text-amber-300">
                                            fichier introuvable
                                        </span>
                                    ) : (
                                        <a
                                            href={routes.personnel.document(piece.id)}
                                            title={`Télécharger ${piece.nomOrigine}`}
                                            className="shrink-0 rounded-lg p-1.5 text-ink-400 transition hover:bg-ink-100 hover:text-ink-700 dark:hover:bg-white/10"
                                        >
                                            <Icon name="upload" className="h-4 w-4 rotate-180" />
                                        </a>
                                    )}

                                    <Decision genre="document" piece={piece} peutGerer={peutGerer} />

                                    {peutGerer && (
                                        <button
                                            type="button"
                                            onClick={() => supprimer(piece)}
                                            aria-label="Retirer du dossier"
                                            className="shrink-0 rounded-lg p-1.5 text-ink-400 transition hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                        >
                                            <Icon name="trash" className="h-4 w-4" />
                                        </button>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                ))}
            </div>

            <Modale titre="Déposer une pièce" ouverte={ouvert} onFermer={() => setOuvert(false)}>
                <form onSubmit={deposer} className="space-y-4">
                    <ErrorSummary errors={formulaire.errors} title="Corrigez ces points" />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Champ libelle="Nature de la pièce" erreur={formulaire.errors.type}>
                            <Select
                                value={formulaire.data.type}
                                onChange={(event) => formulaire.setData('type', event.target.value)}
                            >
                                {Object.entries(types).map(([cle, libelle]) => (
                                    <option key={cle} value={cle}>
                                        {libelle}
                                    </option>
                                ))}
                            </Select>
                        </Champ>

                        <Champ
                            libelle="Intitulé"
                            erreur={formulaire.errors.libelle}
                            aide="Facultatif : la nature de la pièce sert d'intitulé."
                        >
                            <Input
                                value={formulaire.data.libelle}
                                onChange={(event) => formulaire.setData('libelle', event.target.value)}
                                maxLength={255}
                            />
                        </Champ>
                    </div>

                    <Champ
                        libelle="Fichier"
                        erreur={formulaire.errors.fichier}
                        aide="PDF, image, Word ou Excel. 10 Mo au plus."
                    >
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx"
                            onChange={(event) => formulaire.setData('fichier', event.target.files?.[0] ?? null)}
                            required
                            className="field-input file:mr-3 file:rounded-lg file:border-0 file:bg-ink-100 file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-ink-700 dark:file:bg-white/10 dark:file:text-ink-200"
                        />
                    </Champ>

                    <Champ libelle="Note" erreur={formulaire.errors.note}>
                        <Textarea
                            rows={2}
                            value={formulaire.data.note}
                            onChange={(event) => formulaire.setData('note', event.target.value)}
                            maxLength={500}
                        />
                    </Champ>

                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setOuvert(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={formulaire.processing || !formulaire.data.fichier}>
                            {formulaire.processing ? 'Dépôt…' : 'Déposer'}
                        </Bouton>
                    </div>
                </form>
            </Modale>
        </Card>
    );
}

// ---------------------------------------------------------------- bulletins

function Bulletins({ bulletins }: { bulletins: BulletinLigne[] }) {
    return (
        <Card className="p-6">
            <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Douze derniers bulletins</h2>

            <div className="mt-5">
                {bulletins.length === 0 ? (
                    <Vide message="Aucun bulletin édité pour cet agent." icon="wallet" />
                ) : (
                    <Tableau entetes={['Période', 'Employeur', 'Net', 'Statut', '']}>
                        {bulletins.map((bulletin) => (
                            <tr key={bulletin.id}>
                                <td className="px-3 py-2.5 font-medium text-ink-900 dark:text-white">{bulletin.periode}</td>
                                <td className="px-3 py-2.5 text-ink-600 dark:text-ink-300">{bulletin.employeur}</td>
                                <td className="px-3 py-2.5 font-semibold tabular-nums text-ink-900 dark:text-white">{fcfa(bulletin.salaireNet)}</td>
                                <td className="px-3 py-2.5">
                                    <Statut valeur={bulletin.statut} />
                                </td>
                                <td className="px-3 py-2.5 text-right">
                                    <Link
                                        href={routes.personnel.bulletin(bulletin.id)}
                                        className="text-sm font-medium text-teal-700 hover:underline dark:text-teal-300"
                                    >
                                        Voir
                                    </Link>
                                </td>
                            </tr>
                        ))}
                    </Tableau>
                )}
            </div>
        </Card>
    );
}

// ----------------------------------------------------------------- presence

/**
 * La présence d'un mois : la synthèse, les jours, et — pour la RH — sous quel
 * numéro la pointeuse connaît la personne et quel horaire elle suit.
 */
function Presence({ agent, presence, peutGerer }: { agent: Agent; presence: PresenceFiche; peutGerer: boolean }) {
    const identifiants = useForm({
        numero_pointeuse: presence.identifiants.numeroPointeuse ?? '',
        numero_carte: presence.identifiants.numeroCarte ?? '',
        horaire_travail_id: presence.identifiants.horaireId ? String(presence.identifiants.horaireId) : '',
    });

    const changerDeMois = (pas: number) => {
        const [annee, mois] = presence.mois.split('-').map(Number);
        const date = new Date(annee, mois - 1 + pas, 1);
        const cle = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;

        router.get(routes.personnel.agent(agent.userId), { presence: cle }, { only: ['presence'], preserveState: true, preserveScroll: true, replace: true });
    };

    const enregistrer = (event: FormEvent) => {
        event.preventDefault();
        identifiants.put(routes.personnel.controle.agent(agent.userId), { preserveScroll: true });
    };

    return (
        <div className="space-y-6">
            <Card className="p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-1">
                        <button type="button" onClick={() => changerDeMois(-1)} aria-label="Mois précédent" className="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10">
                            <Icon name="chevron-right" className="h-4 w-4 rotate-180" />
                        </button>
                        <h2 className="min-w-[140px] text-center text-sm font-semibold capitalize text-ink-900 dark:text-white">{presence.moisLibelle}</h2>
                        <button type="button" onClick={() => changerDeMois(1)} aria-label="Mois suivant" className="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10">
                            <Icon name="chevron-right" className="h-4 w-4" />
                        </button>
                    </div>
                    <p className="text-xs text-ink-500 dark:text-ink-400">
                        Horaire « {presence.horaire.nom} » : {presence.horaire.heureArrivee} → {presence.horaire.heureDepart}, tolérance{' '}
                        {presence.horaire.tolerance} min{presence.horaire.propre ? ' (propre à l’agent)' : ''}.
                    </p>
                </div>

                <div className="mt-5">
                    <TuilesSynthese synthese={presence.synthese} />
                </div>

                <div className="mt-5">
                    <ListeJours jours={presence.jours} />
                </div>
            </Card>

            {presence.justifications.length > 0 && (
                <Card className="p-6">
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Absences justifiées</h2>
                    <ul className="mt-3 divide-y divide-ink-100 text-sm dark:divide-white/5">
                        {presence.justifications.map((justification) => (
                            <li key={justification.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span className="text-ink-900 dark:text-white">
                                    {justification.typeLibelle}
                                    {justification.motif && <span className="text-ink-500 dark:text-ink-400"> — {justification.motif}</span>}
                                </span>
                                <span className="text-xs text-ink-500 dark:text-ink-400">
                                    {dateCourte(justification.du)} → {dateCourte(justification.au)} · {justification.statutLibelle}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            {peutGerer && (
                <Card className="p-6">
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Pointeuse et horaire</h2>
                    <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                        Sans numéro saisi, la pointeuse doit connaître cette personne sous le numéro{' '}
                        <strong className="tabular-nums">{presence.identifiants.numeroDeduit || '—'}</strong> (les chiffres du matricule).
                    </p>
                    <form onSubmit={enregistrer} className="mt-4 grid gap-4 sm:grid-cols-3">
                        <Champ libelle="Numéro dans la pointeuse" erreur={identifiants.errors.numero_pointeuse} aide="Seulement s'il diffère du matricule.">
                            <Input value={identifiants.data.numero_pointeuse} onChange={(event) => identifiants.setData('numero_pointeuse', event.target.value)} placeholder={presence.identifiants.numeroDeduit} />
                        </Champ>
                        <Champ libelle="Numéro de carte" erreur={identifiants.errors.numero_carte}>
                            <Input value={identifiants.data.numero_carte} onChange={(event) => identifiants.setData('numero_carte', event.target.value)} />
                        </Champ>
                        <Champ libelle="Horaire" erreur={identifiants.errors.horaire_travail_id}>
                            <Select value={identifiants.data.horaire_travail_id} onChange={(event) => identifiants.setData('horaire_travail_id', event.target.value)}>
                                <option value="">Celui de son employeur</option>
                                {presence.horaires.map((horaire) => (
                                    <option key={horaire.id} value={horaire.id}>
                                        {horaire.nom}
                                    </option>
                                ))}
                            </Select>
                        </Champ>
                        <div className="flex justify-end sm:col-span-3">
                            <Bouton type="submit" icon="check" disabled={identifiants.processing}>
                                Enregistrer
                            </Bouton>
                        </div>
                    </form>
                </Card>
            )}
        </div>
    );
}
