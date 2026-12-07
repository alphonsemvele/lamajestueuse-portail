import { Link, router } from '@inertiajs/react';
import Avatar from '@/components/avatar';
import Icon from '@/components/icon';
import { type JourPresence, PastilleStatut } from '@/components/presence';
import { Card, Input, Select } from '@/components/ui';
import PersonnelLayout from '@/layouts/personnel-layout';
import { routes } from '@/lib/utils';
import { Champ, Chiffre, Entete, Tableau, Vide } from '../parts';

interface Ligne extends JourPresence {
    userId: number;
    nom: string;
    matricule: string | null;
    employeur: string | null;
    photoUrl: string | null;
    initiales: string;
}

interface Props {
    jour: string;
    jourLibelle: string;
    filtres: { employeur: number | null };
    employeurs: { id: number; sigle: string }[];
    lignes: Ligne[];
    compte: { presents: number; retards: number; absents: number; justifies: number; nonOuvres: number };
    peutGerer: boolean;
}

/**
 * Qui est là aujourd'hui : les absents d'abord, puis les retards. La journée
 * vient des pointeuses, du bouton du portail et des corrections de la RH.
 */
export default function PresenceDuJour({ jour, jourLibelle, filtres, employeurs, lignes, compte, peutGerer }: Props) {
    const aller = (params: Record<string, string | number | null>) =>
        router.get(
            routes.personnel.controle.jour,
            { jour, employeur: filtres.employeur ?? '', ...params },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    return (
        <PersonnelLayout
            title="Présence du jour"
            peutGerer={peutGerer}
            entete={<Entete titre="Présence du jour" sous={jourLibelle} />}
        >
            <Card className="p-4">
                <div className="flex flex-wrap items-end gap-3">
                    <Champ libelle="Jour">
                        <Input type="date" value={jour} onChange={(event) => event.target.value && aller({ jour: event.target.value })} />
                    </Champ>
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
                    <Link
                        href={`${routes.personnel.controle.registre}?mois=${Number(jour.slice(5, 7))}&annee=${jour.slice(0, 4)}`}
                        className="ml-auto inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:underline dark:text-teal-300"
                    >
                        Registre du mois
                        <Icon name="chevron-right" className="h-3.5 w-3.5" />
                    </Link>
                </div>
            </Card>

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Chiffre libelle="Présents" valeur={String(compte.presents)} icon="check" />
                <Chiffre libelle="En retard" valeur={String(compte.retards)} icon="clock" />
                <Chiffre libelle="Absents" valeur={String(compte.absents)} icon="alert" />
                <Chiffre libelle="Absences justifiées" valeur={String(compte.justifies)} icon="clipboard" />
            </div>

            <Card className="p-4">
                {lignes.length === 0 ? (
                    <Vide message="Personne à suivre dans ce périmètre." icon="users" />
                ) : (
                    <Tableau entetes={['Agent', 'Employeur', 'Arrivée', 'Sortie', 'Statut']}>
                        {lignes.map((ligne) => (
                            <tr key={ligne.userId} className="hover:bg-ink-50/60 dark:hover:bg-white/5">
                                <td className="px-3 py-2.5">
                                    <Link href={routes.personnel.agent(ligne.userId)} className="flex items-center gap-2.5">
                                        <Avatar url={ligne.photoUrl} initials={ligne.initiales} className="h-8 w-8 text-xs" />
                                        <span>
                                            <span className="block font-medium text-ink-900 hover:text-teal-700 dark:text-white">{ligne.nom}</span>
                                            <span className="block text-xs text-ink-500 dark:text-ink-400">{ligne.matricule ?? 'sans matricule'}</span>
                                        </span>
                                    </Link>
                                </td>
                                <td className="px-3 py-2.5 text-ink-600 dark:text-ink-300">{ligne.employeur ?? '—'}</td>
                                <td className="px-3 py-2.5 tabular-nums">
                                    {ligne.arrivee ?? '—'}
                                    {ligne.retard > 0 && <span className="ml-1.5 text-xs text-amber-700 dark:text-amber-300">+{ligne.retard} min</span>}
                                </td>
                                <td className="px-3 py-2.5 tabular-nums">{ligne.sortie ?? '—'}</td>
                                <td className="px-3 py-2.5">
                                    <PastilleStatut statut={ligne.statut} />
                                    {ligne.justification && (
                                        <span className="ml-1.5 text-xs text-ink-500 dark:text-ink-400">
                                            {ligne.justification}
                                            {ligne.justificationEnAttente && ' (en attente)'}
                                        </span>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </Tableau>
                )}
            </Card>
        </PersonnelLayout>
    );
}
