import { router } from '@inertiajs/react';
import Icon from '@/components/icon';
import Pagination from '@/components/pagination';
import { type Horaire, type JourPresence, ListeJours, type SynthesePresence, TuilesSynthese } from '@/components/presence';
import { Card } from '@/components/ui';
import PortalLayout from '@/layouts/portal-layout';
import { routes } from '@/lib/utils';
import type { Paginated } from '@/types';

interface Passage {
    id: number;
    jour: string;
    heure: string;
    sens: 'entree' | 'sortie' | 'inconnu';
    moyen: string;
}

interface Props {
    passages: Paginated<Passage>;
    resume: { jours: number; arrivees: number; departs: number };
    identite: { nom: string; matricule: string | null };
    /** Mes présences : le mois tel que le service RH le voit. */
    presence: {
        mois: string;
        moisLibelle: string;
        precedent: string;
        suivant: string | null;
        jours: JourPresence[];
        synthese: SynthesePresence;
        horaire: Horaire;
        justifications: { id: number; typeLibelle: string; du: string; au: string; statutLibelle: string }[];
    };
}

export default function MesPassages({ passages, resume, identite, presence }: Props) {
    const cases = [
        { libelle: 'Jours présents', valeur: resume.jours, couleur: 'text-ink-900 dark:text-white' },
        { libelle: 'Arrivées', valeur: resume.arrivees, couleur: 'text-emerald-600 dark:text-emerald-400' },
        { libelle: 'Départs', valeur: resume.departs, couleur: 'text-rose-600 dark:text-rose-400' },
    ];

    const allerAuMois = (mois: string) =>
        router.get(routes.mesPassages, { mois }, { only: ['presence'], preserveState: true, preserveScroll: true, replace: true });

    return (
        <PortalLayout title="Arrivée / Départ">
            <div className="mx-auto max-w-4xl space-y-6 px-4 py-6 sm:px-6">
                <header className="flex items-center gap-3">
                    <span className="flex h-11 w-11 items-center justify-center rounded-xl bg-cyan-50 text-cyan-700 dark:bg-cyan-500/15 dark:text-cyan-300">
                        <Icon name="clock" className="h-6 w-6" />
                    </span>
                    <div>
                        <h1 className="text-xl font-semibold text-ink-900 dark:text-white">Arrivée / Départ</h1>
                        <p className="text-sm text-ink-500 dark:text-ink-400">
                            {identite.nom}
                            {identite.matricule ? ` · ${identite.matricule}` : ''} — votre historique de passages.
                        </p>
                    </div>
                </header>

                {/* Mes présences : le même calcul que le registre de la RH, pour soi seul. */}
                <Card className="p-5">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-1">
                            <button type="button" onClick={() => allerAuMois(presence.precedent)} aria-label="Mois précédent" className="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10">
                                <Icon name="chevron-right" className="h-4 w-4 rotate-180" />
                            </button>
                            <h2 className="min-w-[140px] text-center text-sm font-semibold capitalize text-ink-900 dark:text-white">
                                Mes présences — {presence.moisLibelle}
                            </h2>
                            <button
                                type="button"
                                disabled={!presence.suivant}
                                onClick={() => presence.suivant && allerAuMois(presence.suivant)}
                                aria-label="Mois suivant"
                                className="rounded-lg p-2 text-ink-500 hover:bg-ink-100 disabled:opacity-30 dark:hover:bg-white/10"
                            >
                                <Icon name="chevron-right" className="h-4 w-4" />
                            </button>
                        </div>
                        <p className="text-xs text-ink-500 dark:text-ink-400">
                            Horaire : {presence.horaire.heureArrivee} → {presence.horaire.heureDepart}, tolérance {presence.horaire.tolerance} min.
                        </p>
                    </div>
                    <div className="mt-4">
                        <TuilesSynthese synthese={presence.synthese} />
                    </div>
                    <div className="mt-4">
                        <ListeJours jours={presence.jours} />
                    </div>
                    {presence.justifications.length > 0 && (
                        <p className="mt-3 text-xs text-ink-500 dark:text-ink-400">
                            Absences déclarées :{' '}
                            {presence.justifications.map((j) => `${j.typeLibelle} du ${j.du.split('-').reverse().join('/')} au ${j.au.split('-').reverse().join('/')} (${j.statutLibelle.toLowerCase()})`).join(' ; ')}.
                        </p>
                    )}
                </Card>

                <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Mes passages au lecteur</h2>

                <div className="grid grid-cols-3 gap-3">
                    {cases.map((c) => (
                        <Card key={c.libelle} className="p-4">
                            <p className="text-[12px] font-medium uppercase tracking-wide text-ink-500 dark:text-ink-400">
                                {c.libelle}
                            </p>
                            <p className={`mt-1 text-2xl font-bold tabular-nums ${c.couleur}`}>{c.valeur}</p>
                        </Card>
                    ))}
                </div>

                <Card className="overflow-hidden p-0">
                    {passages.data.length === 0 ? (
                        <p className="p-8 text-center text-sm text-ink-500 dark:text-ink-400">
                            Aucun passage sur cette période.
                        </p>
                    ) : (
                        <table className="w-full">
                            <thead>
                                <tr className="border-b border-ink-100 text-left text-[11px] uppercase tracking-wide text-ink-500 dark:border-white/10 dark:text-ink-400">
                                    <th className="px-4 py-2.5 font-medium">Jour</th>
                                    <th className="px-4 py-2.5 font-medium">Heure</th>
                                    <th className="px-4 py-2.5 font-medium">Sens</th>
                                    <th className="px-4 py-2.5 font-medium">Moyen</th>
                                </tr>
                            </thead>
                            <tbody>
                                {passages.data.map((p) => (
                                    <tr
                                        key={p.id}
                                        className="border-b border-ink-50 text-sm last:border-0 dark:border-white/5"
                                    >
                                        <td className="px-4 py-2.5 tabular-nums text-ink-700 dark:text-ink-200">{p.jour}</td>
                                        <td className="px-4 py-2.5 font-medium tabular-nums text-ink-900 dark:text-white">
                                            {p.heure}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {p.sens === 'entree' ? (
                                                <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[12px] font-semibold text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                                                    ↓ Arrivée
                                                </span>
                                            ) : p.sens === 'sortie' ? (
                                                <span className="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2 py-0.5 text-[12px] font-semibold text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">
                                                    ↑ Départ
                                                </span>
                                            ) : (
                                                <span className="text-ink-400">—</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2.5 text-ink-600 dark:text-ink-300">{p.moyen}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </Card>

                <Pagination page={passages} />
            </div>
        </PortalLayout>
    );
}
