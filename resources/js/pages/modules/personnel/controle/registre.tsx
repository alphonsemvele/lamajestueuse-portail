import { router } from '@inertiajs/react';
import Icon from '@/components/icon';
import { CODES_STATUT, LIBELLES_STATUT, type StatutPresence, type SynthesePresence, TONS_STATUT } from '@/components/presence';
import { Card, Select } from '@/components/ui';
import PersonnelLayout from '@/layouts/personnel-layout';
import { cn, routes } from '@/lib/utils';
import { Champ, Entete, MOIS, Vide } from '../parts';

interface Ligne {
    userId: number;
    nom: string;
    matricule: string | null;
    employeur: string | null;
    jours: { statut: StatutPresence; arrivee: string | null; sortie: string | null; retard: number; justification: string | null }[];
    synthese: SynthesePresence;
}

interface Props {
    periode: { mois: number; annee: number };
    filtres: { employeur: number | null };
    employeurs: { id: number; sigle: string }[];
    jours: { numero: number; date: string; semaine: string; weekEnd: boolean }[];
    lignes: Ligne[];
    peutGerer: boolean;
}

/**
 * Le registre du mois : une ligne par agent, une case par jour, la synthèse
 * au bout. Il s'emporte en tableur pour la paie ou l'archive.
 */
export default function RegistrePresence({ periode, filtres, employeurs, jours, lignes, peutGerer }: Props) {
    const aller = (params: Record<string, string | number>) =>
        router.get(
            routes.personnel.controle.registre,
            { mois: periode.mois, annee: periode.annee, employeur: filtres.employeur ?? '', ...params },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const decaler = (pas: number) => {
        const date = new Date(periode.annee, periode.mois - 1 + pas, 1);
        aller({ mois: date.getMonth() + 1, annee: date.getFullYear() });
    };

    const lienExport = `${routes.personnel.controle.registreExport}?mois=${periode.mois}&annee=${periode.annee}${
        filtres.employeur ? `&employeur=${filtres.employeur}` : ''
    }`;

    return (
        <PersonnelLayout
            title="Registre de présence"
            peutGerer={peutGerer}
            entete={
                <Entete titre="Registre de présence" sous={`${MOIS[periode.mois - 1]} ${periode.annee} · ${lignes.length} agent(s)`}>
                    <a
                        href={lienExport}
                        className="inline-flex items-center gap-2 rounded-xl border border-ink-200 bg-white px-3.5 py-2 text-sm font-medium text-ink-700 hover:bg-ink-50 dark:border-white/10 dark:bg-white/5 dark:text-ink-200"
                    >
                        <Icon name="download" className="h-4 w-4" />
                        Tableur (CSV)
                    </a>
                </Entete>
            }
        >
            <Card className="p-4">
                <div className="flex flex-wrap items-end gap-3">
                    <div className="flex items-center gap-1">
                        <button type="button" onClick={() => decaler(-1)} aria-label="Mois précédent" className="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10">
                            <Icon name="chevron-right" className="h-4 w-4 rotate-180" />
                        </button>
                        <span className="min-w-[140px] text-center text-sm font-semibold capitalize text-ink-900 dark:text-white">
                            {MOIS[periode.mois - 1]} {periode.annee}
                        </span>
                        <button type="button" onClick={() => decaler(1)} aria-label="Mois suivant" className="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10">
                            <Icon name="chevron-right" className="h-4 w-4" />
                        </button>
                    </div>
                    <Champ libelle="Employeur">
                        <Select value={filtres.employeur ?? ''} onChange={(event) => aller({ employeur: event.target.value })} className="w-auto">
                            <option value="">Tous</option>
                            {employeurs.map((employeur) => (
                                <option key={employeur.id} value={employeur.id}>
                                    {employeur.sigle}
                                </option>
                            ))}
                        </Select>
                    </Champ>
                    <div className="ml-auto flex flex-wrap gap-2 text-[11px]">
                        {(['present', 'retard', 'depart_anticipe', 'absent', 'justifie', 'ferie'] as StatutPresence[]).map((statut) => (
                            <span key={statut} className="inline-flex items-center gap-1">
                                <span className={cn('grid h-5 w-5 place-items-center rounded font-semibold', TONS_STATUT[statut])}>{CODES_STATUT[statut]}</span>
                                <span className="text-ink-500 dark:text-ink-400">{LIBELLES_STATUT[statut]}</span>
                            </span>
                        ))}
                    </div>
                </div>
            </Card>

            <Card className="p-0">
                {lignes.length === 0 ? (
                    <Vide message="Personne à suivre dans ce périmètre." icon="users" />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead>
                                <tr className="border-b border-ink-200 text-[10px] uppercase text-ink-400 dark:border-white/10">
                                    <th className="sticky left-0 z-10 bg-white px-3 py-2 text-left font-medium dark:bg-ink-900">Agent</th>
                                    {jours.map((jour) => (
                                        <th key={jour.date} className={cn('px-0.5 py-2 text-center font-medium', jour.weekEnd && 'text-ink-300')}>
                                            <span className="block">{jour.semaine}</span>
                                            <span className="block tabular-nums">{jour.numero}</span>
                                        </th>
                                    ))}
                                    <th className="px-2 py-2 text-right font-medium" title="Présents / jours ouvrés">Prés.</th>
                                    <th className="px-2 py-2 text-right font-medium" title="Absences non justifiées">Abs.</th>
                                    <th className="px-2 py-2 text-right font-medium" title="Retards (minutes cumulées)">Ret.</th>
                                    <th className="px-2 py-2 text-right font-medium">Heures</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-ink-100 dark:divide-white/5">
                                {lignes.map((ligne) => (
                                    <tr key={ligne.userId}>
                                        <td className="sticky left-0 z-10 max-w-[200px] bg-white px-3 py-1.5 dark:bg-ink-900">
                                            <a href={routes.personnel.agent(ligne.userId)} className="block truncate font-medium text-ink-900 hover:underline dark:text-white">
                                                {ligne.nom}
                                            </a>
                                            <span className="text-[10px] text-ink-400">
                                                {ligne.matricule ?? '—'}
                                                {ligne.employeur && ` · ${ligne.employeur}`}
                                            </span>
                                        </td>
                                        {ligne.jours.map((jour, index) => (
                                            <td key={index} className="px-0.5 py-1 text-center">
                                                <span
                                                    title={[
                                                        jours[index]?.date,
                                                        LIBELLES_STATUT[jour.statut],
                                                        jour.arrivee && `arrivée ${jour.arrivee}`,
                                                        jour.sortie && `sortie ${jour.sortie}`,
                                                        jour.retard > 0 && `${jour.retard} min de retard`,
                                                        jour.justification,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                    className={cn('mx-auto grid h-6 w-6 place-items-center rounded font-semibold', TONS_STATUT[jour.statut])}
                                                >
                                                    {CODES_STATUT[jour.statut]}
                                                </span>
                                            </td>
                                        ))}
                                        <td className="px-2 py-1 text-right tabular-nums">
                                            {ligne.synthese.presents}/{ligne.synthese.joursOuvres}
                                        </td>
                                        <td className={cn('px-2 py-1 text-right tabular-nums', ligne.synthese.absencesNonJustifiees > 0 && 'font-semibold text-red-600 dark:text-red-400')}>
                                            {ligne.synthese.absencesNonJustifiees}
                                        </td>
                                        <td className="px-2 py-1 text-right tabular-nums">
                                            {ligne.synthese.retards}
                                            {ligne.synthese.minutesRetard > 0 && <span className="text-ink-400"> ({ligne.synthese.minutesRetard})</span>}
                                        </td>
                                        <td className="px-2 py-1 text-right tabular-nums">{ligne.synthese.heures}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
        </PersonnelLayout>
    );
}
