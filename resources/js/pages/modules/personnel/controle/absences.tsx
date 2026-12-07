import { router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import Icon from '@/components/icon';
import Pagination from '@/components/pagination';
import { Alert, Card, Input, Select, Textarea } from '@/components/ui';
import PersonnelLayout from '@/layouts/personnel-layout';
import { cn, routes } from '@/lib/utils';
import type { Paginated, SharedProps } from '@/types';
import { Bouton, Champ, Entete, Modale, Tableau, Vide } from '../parts';

interface Justification {
    id: number;
    userId: number;
    agent: string | null;
    matricule: string | null;
    type: string;
    typeLibelle: string;
    du: string;
    au: string;
    motif: string | null;
    aUnePiece: boolean;
    pieceNom: string | null;
    statut: 'en_attente' | 'validee' | 'refusee';
    statutLibelle: string;
    decidePar: string | null;
}

interface Correction {
    id: number;
    userId: number;
    agent: string | null;
    jour: string;
    heureArrivee: string | null;
    heureDepart: string | null;
    motif: string;
    avant: { arrivee: string | null; sortie: string | null; source: string | null } | null;
    auteur: string | null;
    saisieLe: string | null;
}

interface Props {
    justifications: Paginated<Justification>;
    corrections: Correction[];
    filtres: { statut: string | null };
    types: Record<string, string>;
    statuts: Record<string, string>;
    agents: { id: number; nom: string; matricule: string | null }[];
    peutGerer: boolean;
}

const tonsJustification: Record<string, string> = {
    en_attente: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-200',
    validee: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200',
    refusee: 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300',
};

function date(valeur: string | null): string {
    if (!valeur) return '—';
    const [annee, mois, jour] = valeur.split('-');

    return `${jour}/${mois}/${annee}`;
}

/** Choix d'un agent du périmètre, avec son matricule. */
function ChoixAgent({ agents, valeur, onChange }: { agents: Props['agents']; valeur: string; onChange: (id: string) => void }) {
    return (
        <Select value={valeur} onChange={(event) => onChange(event.target.value)} required>
            <option value="">Choisir…</option>
            {agents.map((agent) => (
                <option key={agent.id} value={agent.id}>
                    {agent.nom}
                    {agent.matricule ? ` — ${agent.matricule}` : ''}
                </option>
            ))}
        </Select>
    );
}

/**
 * Les absences justifiées (congé, maladie, mission…) et les corrections de
 * présence (oubli de badge) : ce que la RH ajoute à ce que disent les
 * pointeuses. Chaque correction garde l'état d'avant, son motif et son auteur.
 */
export default function AbsencesEtCorrections({ justifications, corrections, filtres, types, statuts, agents, peutGerer }: Props) {
    const { errors } = usePage<SharedProps & { errors: Record<string, string> }>().props;
    const [justifier, setJustifier] = useState(false);
    const [corriger, setCorriger] = useState(false);

    const justification = useForm<{ user_id: string; type: string; du: string; au: string; motif: string; statut: string; piece: File | null }>({
        user_id: '',
        type: 'conge',
        du: '',
        au: '',
        motif: '',
        statut: 'validee',
        piece: null,
    });

    const correction = useForm({ user_id: '', jour: '', heure_arrivee: '', heure_depart: '', motif: '' });

    const envoyerJustification = (event: FormEvent) => {
        event.preventDefault();
        justification.post(routes.personnel.controle.justifications, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setJustifier(false);
                justification.reset();
            },
        });
    };

    const envoyerCorrection = (event: FormEvent) => {
        event.preventDefault();
        correction.post(routes.personnel.controle.corrections, {
            preserveScroll: true,
            onSuccess: () => {
                setCorriger(false);
                correction.reset();
            },
        });
    };

    const trancher = (ligne: Justification, decision: 'validee' | 'refusee') =>
        router.put(routes.personnel.controle.justification(ligne.id), { decision }, { preserveScroll: true });

    return (
        <PersonnelLayout
            title="Absences & corrections"
            peutGerer={peutGerer}
            entete={
                <Entete titre="Absences & corrections" sous="Justifier une absence, corriger une journée mal badgée.">
                    {peutGerer && (
                        <>
                            <Bouton variante="secondaire" icon="pencil" onClick={() => setCorriger(true)}>
                                Corriger une journée
                            </Bouton>
                            <Bouton icon="plus" onClick={() => setJustifier(true)}>
                                Justifier une absence
                            </Bouton>
                        </>
                    )}
                </Entete>
            }
        >
            <Card className="p-4">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Justifications d'absence</h2>
                    <div className="flex flex-wrap gap-1">
                        {[['', 'Toutes'], ...Object.entries(statuts)].map(([cle, libelle]) => (
                            <button
                                key={cle}
                                type="button"
                                onClick={() => router.get(routes.personnel.controle.absences, { statut: cle }, { preserveState: true, replace: true })}
                                className={cn(
                                    'rounded-lg px-3 py-1.5 text-xs font-medium transition',
                                    (filtres.statut ?? '') === cle ? 'bg-teal-600 text-white' : 'text-ink-600 hover:bg-ink-100 dark:text-ink-300 dark:hover:bg-white/5',
                                )}
                            >
                                {libelle}
                            </button>
                        ))}
                    </div>
                </div>

                {justifications.data.length === 0 ? (
                    <Vide message="Aucune justification enregistrée." icon="clipboard" />
                ) : (
                    <Tableau entetes={['Agent', 'Motif', 'Période', 'Pièce', 'Statut', '']}>
                        {justifications.data.map((ligne) => (
                            <tr key={ligne.id}>
                                <td className="px-3 py-2.5">
                                    <a href={routes.personnel.agent(ligne.userId)} className="font-medium text-ink-900 hover:underline dark:text-white">
                                        {ligne.agent}
                                    </a>
                                    <p className="text-xs text-ink-500 dark:text-ink-400">{ligne.matricule}</p>
                                </td>
                                <td className="px-3 py-2.5">
                                    <p className="text-ink-900 dark:text-white">{ligne.typeLibelle}</p>
                                    {ligne.motif && <p className="text-xs text-ink-500 dark:text-ink-400">{ligne.motif}</p>}
                                </td>
                                <td className="px-3 py-2.5 tabular-nums text-ink-600 dark:text-ink-300">
                                    {ligne.du === ligne.au ? date(ligne.du) : `${date(ligne.du)} → ${date(ligne.au)}`}
                                </td>
                                <td className="px-3 py-2.5">
                                    {ligne.aUnePiece ? (
                                        <a href={routes.personnel.controle.justificationPiece(ligne.id)} className="inline-flex items-center gap-1 text-sm text-teal-700 hover:underline dark:text-teal-300">
                                            <Icon name="download" className="h-3.5 w-3.5" />
                                            {ligne.pieceNom ?? 'Pièce'}
                                        </a>
                                    ) : (
                                        <span className="text-ink-400">—</span>
                                    )}
                                </td>
                                <td className="px-3 py-2.5">
                                    <span className={cn('inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-semibold', tonsJustification[ligne.statut])}>
                                        {ligne.statutLibelle}
                                    </span>
                                    {ligne.decidePar && <p className="mt-0.5 text-[11px] text-ink-400">par {ligne.decidePar}</p>}
                                </td>
                                <td className="px-3 py-2.5">
                                    {peutGerer && (
                                        <div className="flex items-center justify-end gap-1">
                                            {ligne.statut !== 'validee' && (
                                                <button type="button" onClick={() => trancher(ligne, 'validee')} className="rounded-lg px-2 py-1 text-xs font-medium text-emerald-700 hover:bg-emerald-50 dark:text-emerald-300 dark:hover:bg-emerald-500/10">
                                                    Valider
                                                </button>
                                            )}
                                            {ligne.statut !== 'refusee' && (
                                                <button type="button" onClick={() => trancher(ligne, 'refusee')} className="rounded-lg px-2 py-1 text-xs font-medium text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10">
                                                    Refuser
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                aria-label={`Supprimer la justification de ${ligne.agent ?? 'cet agent'}`}
                                                onClick={() => confirm('Supprimer cette justification ?') && router.delete(routes.personnel.controle.justification(ligne.id), { preserveScroll: true })}
                                                className="rounded-lg p-1.5 text-ink-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                            >
                                                <Icon name="trash" className="h-4 w-4" />
                                            </button>
                                        </div>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </Tableau>
                )}
                <Pagination page={justifications} />
            </Card>

            <Card className="p-4">
                <h2 className="mb-3 text-sm font-semibold text-ink-900 dark:text-white">Dernières corrections</h2>
                {corrections.length === 0 ? (
                    <Vide message="Aucune journée corrigée." icon="pencil" />
                ) : (
                    <Tableau entetes={['Agent', 'Jour', 'Avant', 'Après', 'Motif', 'Saisie']}>
                        {corrections.map((ligne) => (
                            <tr key={ligne.id}>
                                <td className="px-3 py-2.5 font-medium text-ink-900 dark:text-white">{ligne.agent}</td>
                                <td className="px-3 py-2.5 tabular-nums">{date(ligne.jour)}</td>
                                <td className="px-3 py-2.5 tabular-nums text-ink-500 dark:text-ink-400">
                                    {ligne.avant ? `${ligne.avant.arrivee ?? '—'} → ${ligne.avant.sortie ?? '—'}` : 'rien'}
                                </td>
                                <td className="px-3 py-2.5 tabular-nums">
                                    {ligne.heureArrivee ?? '='} → {ligne.heureDepart ?? '='}
                                </td>
                                <td className="px-3 py-2.5 text-ink-600 dark:text-ink-300">{ligne.motif}</td>
                                <td className="px-3 py-2.5 text-xs text-ink-500 dark:text-ink-400">
                                    {ligne.auteur}
                                    <br />
                                    {ligne.saisieLe}
                                </td>
                            </tr>
                        ))}
                    </Tableau>
                )}
            </Card>

            <Modale titre="Justifier une absence" ouverte={justifier} onFermer={() => setJustifier(false)}>
                <form onSubmit={envoyerJustification} className="space-y-4">
                    <Champ libelle="Agent" erreur={justification.errors.user_id}>
                        <ChoixAgent agents={agents} valeur={justification.data.user_id} onChange={(id) => justification.setData('user_id', id)} />
                    </Champ>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Champ libelle="Motif" erreur={justification.errors.type}>
                            <Select value={justification.data.type} onChange={(event) => justification.setData('type', event.target.value)}>
                                {Object.entries(types).map(([cle, libelle]) => (
                                    <option key={cle} value={cle}>
                                        {libelle}
                                    </option>
                                ))}
                            </Select>
                        </Champ>
                        <Champ libelle="Du" erreur={justification.errors.du}>
                            <Input type="date" value={justification.data.du} onChange={(event) => justification.setData('du', event.target.value)} required />
                        </Champ>
                        <Champ libelle="Au" erreur={justification.errors.au}>
                            <Input type="date" value={justification.data.au} onChange={(event) => justification.setData('au', event.target.value)} required />
                        </Champ>
                    </div>
                    <Champ libelle="Précisions" erreur={justification.errors.motif}>
                        <Textarea rows={2} value={justification.data.motif} onChange={(event) => justification.setData('motif', event.target.value)} />
                    </Champ>
                    <Champ libelle="Pièce (facultative)" erreur={justification.errors.piece} aide="Certificat, ordre de mission… PDF ou image, 10 Mo au plus.">
                        <Input type="file" accept=".pdf,image/*" onChange={(event) => justification.setData('piece', event.target.files?.[0] ?? null)} />
                    </Champ>
                    <Champ libelle="Décision">
                        <Select value={justification.data.statut} onChange={(event) => justification.setData('statut', event.target.value)}>
                            <option value="validee">Validée d'emblée</option>
                            <option value="en_attente">En attente de la pièce</option>
                        </Select>
                    </Champ>
                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setJustifier(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={justification.processing}>
                            Enregistrer
                        </Bouton>
                    </div>
                </form>
            </Modale>

            <Modale titre="Corriger une journée" ouverte={corriger} onFermer={() => setCorriger(false)}>
                <form onSubmit={envoyerCorrection} className="space-y-4">
                    <Alert tone="info">
                        La journée corrigée fait foi : un passage arrivé ensuite ne la modifie plus. L'état d'avant reste consultable.
                    </Alert>
                    {errors?.pointage && <Alert tone="danger">{errors.pointage}</Alert>}
                    <Champ libelle="Agent" erreur={correction.errors.user_id}>
                        <ChoixAgent agents={agents} valeur={correction.data.user_id} onChange={(id) => correction.setData('user_id', id)} />
                    </Champ>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Champ libelle="Jour" erreur={correction.errors.jour}>
                            <Input type="date" value={correction.data.jour} onChange={(event) => correction.setData('jour', event.target.value)} required />
                        </Champ>
                        <Champ libelle="Arrivée" erreur={correction.errors.heure_arrivee}>
                            <Input type="time" value={correction.data.heure_arrivee} onChange={(event) => correction.setData('heure_arrivee', event.target.value)} />
                        </Champ>
                        <Champ libelle="Sortie" erreur={correction.errors.heure_depart}>
                            <Input type="time" value={correction.data.heure_depart} onChange={(event) => correction.setData('heure_depart', event.target.value)} />
                        </Champ>
                    </div>
                    <Champ libelle="Motif" erreur={correction.errors.motif} aide="Obligatoire : il reste attaché à la journée.">
                        <Textarea rows={2} value={correction.data.motif} onChange={(event) => correction.setData('motif', event.target.value)} required />
                    </Champ>
                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setCorriger(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={correction.processing}>
                            Corriger
                        </Bouton>
                    </div>
                </form>
            </Modale>
        </PersonnelLayout>
    );
}
