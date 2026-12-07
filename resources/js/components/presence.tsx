import { cn } from '@/lib/utils';

/** Une journée telle que le contrôle de présence la calcule (CalculPresence). */
export interface JourPresence {
    date: string;
    jourSemaine: number;
    ouvre: boolean;
    statut: StatutPresence;
    libelle: string;
    arrivee: string | null;
    sortie: string | null;
    source: 'manuel' | 'pointeuse' | 'correction' | null;
    retard: number;
    departAnticipe: number;
    minutesTravaillees: number;
    justification: string | null;
    justificationEnAttente: boolean;
    sortieManquante: boolean;
}

export type StatutPresence =
    | 'present'
    | 'retard'
    | 'depart_anticipe'
    | 'absent'
    | 'justifie'
    | 'non_ouvre'
    | 'ferie'
    | 'non_suivi'
    | 'a_venir';

export interface SynthesePresence {
    joursOuvres: number;
    joursOuvresDuMois: number;
    presents: number;
    absencesJustifiees: number;
    absencesNonJustifiees: number;
    retards: number;
    minutesRetard: number;
    departsAnticipes: number;
    minutesDepartAnticipe: number;
    minutesTravaillees: number;
    heures: number;
    heuresAttendues: number;
}

export interface Horaire {
    id?: number;
    nom: string;
    heureArrivee: string;
    heureDepart: string;
    tolerance: number;
    jours: number[];
    parDefaut?: boolean;
}

export const LIBELLES_STATUT: Record<StatutPresence, string> = {
    present: 'Présent',
    retard: 'En retard',
    depart_anticipe: 'Départ anticipé',
    absent: 'Absent',
    justifie: 'Absence justifiée',
    non_ouvre: 'Non ouvré',
    ferie: 'Férié',
    non_suivi: 'Non suivi',
    a_venir: 'À venir',
};

/** Une lettre par statut, pour la grille du registre. */
export const CODES_STATUT: Record<StatutPresence, string> = {
    present: 'P',
    retard: 'R',
    depart_anticipe: 'D',
    absent: 'A',
    justifie: 'J',
    non_ouvre: '',
    ferie: 'F',
    non_suivi: '',
    a_venir: '',
};

export const TONS_STATUT: Record<StatutPresence, string> = {
    present: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200',
    retard: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-200',
    depart_anticipe: 'bg-orange-100 text-orange-800 dark:bg-orange-500/15 dark:text-orange-200',
    absent: 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300',
    justifie: 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-200',
    non_ouvre: 'bg-ink-50 text-ink-400 dark:bg-white/5 dark:text-ink-500',
    ferie: 'bg-violet-100 text-violet-800 dark:bg-violet-500/15 dark:text-violet-200',
    non_suivi: 'bg-ink-50 text-ink-400 dark:bg-white/5 dark:text-ink-500',
    a_venir: 'bg-transparent text-ink-300 dark:text-ink-600',
};

export const JOURS_COURTS = ['', 'Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];

/** « 2026-11-19 » devient « 19/11 ». */
export function jourCourt(date: string): string {
    const [, mois, jour] = date.split('-');

    return `${jour}/${mois}`;
}

/** 95 minutes deviennent « 1 h 35 ». */
export function duree(minutes: number): string {
    if (minutes <= 0) return '—';

    const heures = Math.floor(minutes / 60);
    const reste = minutes % 60;

    return heures > 0 ? `${heures} h ${String(reste).padStart(2, '0')}` : `${reste} min`;
}

export function PastilleStatut({ statut, className }: { statut: StatutPresence; className?: string }) {
    return (
        <span className={cn('inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-semibold', TONS_STATUT[statut], className)}>
            {LIBELLES_STATUT[statut]}
        </span>
    );
}

/** Les chiffres d'un mois de présence, en tuiles. */
export function TuilesSynthese({ synthese }: { synthese: SynthesePresence }) {
    const tuiles = [
        { libelle: 'Jours ouvrés', valeur: synthese.joursOuvres, detail: `${synthese.joursOuvresDuMois} dans le mois`, ton: 'text-ink-900 dark:text-white' },
        { libelle: 'Présent', valeur: synthese.presents, detail: `${synthese.heures} h travaillées`, ton: 'text-emerald-700 dark:text-emerald-300' },
        {
            libelle: 'Absences non justifiées',
            valeur: synthese.absencesNonJustifiees,
            detail: `${synthese.absencesJustifiees} justifiée(s)`,
            ton: synthese.absencesNonJustifiees > 0 ? 'text-red-600 dark:text-red-400' : 'text-ink-900 dark:text-white',
        },
        {
            libelle: 'Retards',
            valeur: synthese.retards,
            detail: synthese.minutesRetard > 0 ? `${duree(synthese.minutesRetard)} cumulées` : 'aucun',
            ton: synthese.retards > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-ink-900 dark:text-white',
        },
    ];

    return (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            {tuiles.map((tuile) => (
                <div key={tuile.libelle} className="rounded-xl border border-ink-200 p-3.5 dark:border-white/10">
                    <p className="text-[11px] uppercase tracking-wide text-ink-400">{tuile.libelle}</p>
                    <p className={cn('mt-0.5 text-2xl font-semibold tabular-nums', tuile.ton)}>{tuile.valeur}</p>
                    <p className="text-xs text-ink-500 dark:text-ink-400">{tuile.detail}</p>
                </div>
            ))}
        </div>
    );
}

/** Les jours d'un mois, un par ligne : ce qui s'est passé et ce que le calcul en dit. */
export function ListeJours({ jours }: { jours: JourPresence[] }) {
    const visibles = jours.filter((jour) => jour.statut !== 'a_venir');

    if (visibles.length === 0) {
        return <p className="py-6 text-center text-sm text-ink-500 dark:text-ink-400">Rien à montrer pour ce mois.</p>;
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full min-w-[560px] text-left text-sm">
                <thead>
                    <tr className="border-b border-ink-200 text-[11px] uppercase tracking-wide text-ink-400 dark:border-white/10">
                        <th className="px-3 py-2 font-medium">Jour</th>
                        <th className="px-3 py-2 font-medium">Arrivée</th>
                        <th className="px-3 py-2 font-medium">Sortie</th>
                        <th className="px-3 py-2 font-medium">Durée</th>
                        <th className="px-3 py-2 font-medium">Statut</th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-ink-100 dark:divide-white/5">
                    {[...visibles].reverse().map((jour) => (
                        <tr key={jour.date} className={cn(!jour.ouvre && 'text-ink-400')}>
                            <td className="px-3 py-2 tabular-nums">
                                <span className="text-ink-500 dark:text-ink-400">{JOURS_COURTS[jour.jourSemaine]}</span>{' '}
                                <span className="font-medium text-ink-900 dark:text-white">{jourCourt(jour.date)}</span>
                            </td>
                            <td className="px-3 py-2 tabular-nums">
                                {jour.arrivee ?? '—'}
                                {jour.retard > 0 && <span className="ml-1.5 text-xs text-amber-700 dark:text-amber-300">+{jour.retard} min</span>}
                            </td>
                            <td className="px-3 py-2 tabular-nums">
                                {jour.sortie ?? (jour.sortieManquante ? <span className="text-xs text-orange-600">non badgée</span> : '—')}
                                {jour.departAnticipe > 0 && (
                                    <span className="ml-1.5 text-xs text-orange-700 dark:text-orange-300">−{jour.departAnticipe} min</span>
                                )}
                            </td>
                            <td className="px-3 py-2 tabular-nums text-ink-600 dark:text-ink-300">{duree(jour.minutesTravaillees)}</td>
                            <td className="px-3 py-2">
                                <PastilleStatut statut={jour.statut} />
                                {jour.justification && (
                                    <span className="ml-1.5 text-xs text-ink-500 dark:text-ink-400">
                                        {jour.justification}
                                        {jour.justificationEnAttente && ' (en attente)'}
                                    </span>
                                )}
                                {jour.source === 'correction' && <span className="ml-1.5 text-xs text-ink-400">corrigé RH</span>}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
