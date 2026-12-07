import { router } from '@inertiajs/react';
import Icon from '@/components/icon';
import Pagination from '@/components/pagination';
import { Card, Input } from '@/components/ui';
import PortalLayout from '@/layouts/portal-layout';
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
    filtres: { du: string; au: string };
    resume: { jours: number; arrivees: number; departs: number };
    identite: { nom: string; matricule: string | null };
}

export default function MesPassages({ passages, filtres, resume, identite }: Props) {
    const voir = (champs: Partial<{ du: string; au: string }>) => {
        router.get('/mes-passages', { du: filtres.du, au: filtres.au, ...champs }, { preserveState: true });
    };

    const aujourdhui = new Date().toISOString().slice(0, 10);

    const cases = [
        { libelle: 'Jours présents', valeur: resume.jours, couleur: 'text-ink-900 dark:text-white' },
        { libelle: 'Arrivées', valeur: resume.arrivees, couleur: 'text-emerald-600 dark:text-emerald-400' },
        { libelle: 'Départs', valeur: resume.departs, couleur: 'text-rose-600 dark:text-rose-400' },
    ];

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

                <Card className="flex flex-wrap items-end gap-3 p-4">
                    <label className="block">
                        <span className="mb-1 block text-[13px] font-medium text-ink-700 dark:text-ink-200">Du</span>
                        <Input
                            type="date"
                            value={filtres.du}
                            max={aujourdhui}
                            onChange={(event) => voir({ du: event.target.value })}
                            className="w-44"
                        />
                    </label>
                    <label className="block">
                        <span className="mb-1 block text-[13px] font-medium text-ink-700 dark:text-ink-200">Au</span>
                        <Input
                            type="date"
                            value={filtres.au}
                            max={aujourdhui}
                            onChange={(event) => voir({ au: event.target.value })}
                            className="w-44"
                        />
                    </label>
                </Card>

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
