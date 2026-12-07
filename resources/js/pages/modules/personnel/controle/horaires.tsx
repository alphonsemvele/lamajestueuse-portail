import { router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import Icon from '@/components/icon';
import type { Horaire } from '@/components/presence';
import { Card, Input, Select } from '@/components/ui';
import PersonnelLayout from '@/layouts/personnel-layout';
import { routes } from '@/lib/utils';
import { Bouton, Champ, Entete, Modale, Tableau, Vide } from '../parts';

interface HoraireLigne extends Horaire {
    id: number;
    agents: number | null;
    employeurs: string[];
}

interface Props {
    horaires: HoraireLigne[];
    employeurs: { id: number; sigle: string; nom: string; horaireId: number | null }[];
    horaireConfiguration: Horaire;
    jours: Record<string, string>;
    peutGerer: boolean;
}

const vide = { nom: '', heure_arrivee: '08:00', heure_depart: '17:00', tolerance_minutes: 15, jours_ouvres: [1, 2, 3, 4, 5], par_defaut: false };

function joursLisibles(jours: number[], libelles: Record<string, string>): string {
    return jours.map((jour) => libelles[jour]).join(', ');
}

/**
 * Les horaires de travail : arrivée, départ, tolérance avant de parler de
 * retard, jours ouvrés. Un agent suit le sien, sinon celui de son employeur,
 * sinon l'horaire par défaut.
 */
export default function Horaires({ horaires, employeurs, horaireConfiguration, jours, peutGerer }: Props) {
    const [edite, setEdite] = useState<HoraireLigne | null>(null);
    const [ouvert, setOuvert] = useState(false);
    const formulaire = useForm(vide);

    const ouvrir = (horaire: HoraireLigne | null) => {
        setEdite(horaire);
        formulaire.clearErrors();
        formulaire.setData(
            horaire
                ? {
                      nom: horaire.nom,
                      heure_arrivee: horaire.heureArrivee,
                      heure_depart: horaire.heureDepart,
                      tolerance_minutes: horaire.tolerance,
                      jours_ouvres: horaire.jours,
                      par_defaut: Boolean(horaire.parDefaut),
                  }
                : vide,
        );
        setOuvert(true);
    };

    const envoyer = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => setOuvert(false) };

        if (edite) {
            formulaire.put(routes.personnel.controle.horaire(edite.id), options);
        } else {
            formulaire.post(routes.personnel.controle.horaires, options);
        }
    };

    const basculerJour = (jour: number) =>
        formulaire.setData(
            'jours_ouvres',
            formulaire.data.jours_ouvres.includes(jour)
                ? formulaire.data.jours_ouvres.filter((j) => j !== jour)
                : [...formulaire.data.jours_ouvres, jour].sort(),
        );

    const parDefaut = horaires.find((horaire) => horaire.parDefaut);

    return (
        <PersonnelLayout
            title="Horaires de travail"
            peutGerer={peutGerer}
            entete={
                <Entete titre="Horaires de travail" sous="Ce qui fait un retard, un départ anticipé ou un jour non ouvré.">
                    {peutGerer && (
                        <Bouton icon="plus" onClick={() => ouvrir(null)}>
                            Nouvel horaire
                        </Bouton>
                    )}
                </Entete>
            }
        >
            {!parDefaut && (
                <Card className="p-4 text-sm text-ink-600 dark:text-ink-300">
                    Aucun horaire par défaut : s'applique celui de la configuration — {horaireConfiguration.heureArrivee} →{' '}
                    {horaireConfiguration.heureDepart}, tolérance {horaireConfiguration.tolerance} min,{' '}
                    {joursLisibles(horaireConfiguration.jours, jours)}.
                </Card>
            )}

            <Card className="p-4">
                {horaires.length === 0 ? (
                    <Vide message="Aucun horaire enregistré." icon="clock" />
                ) : (
                    <Tableau entetes={['Horaire', 'Arrivée', 'Départ', 'Tolérance', 'Jours', 'Suivi par', '']}>
                        {horaires.map((horaire) => (
                            <tr key={horaire.id}>
                                <td className="px-3 py-2.5 font-medium text-ink-900 dark:text-white">
                                    {horaire.nom}
                                    {horaire.parDefaut && <span className="ml-2 rounded-full bg-teal-100 px-2 py-0.5 text-[11px] font-semibold text-teal-800 dark:bg-teal-500/15 dark:text-teal-200">par défaut</span>}
                                </td>
                                <td className="px-3 py-2.5 tabular-nums">{horaire.heureArrivee}</td>
                                <td className="px-3 py-2.5 tabular-nums">{horaire.heureDepart}</td>
                                <td className="px-3 py-2.5 tabular-nums">{horaire.tolerance} min</td>
                                <td className="px-3 py-2.5 text-ink-600 dark:text-ink-300">{joursLisibles(horaire.jours, jours)}</td>
                                <td className="px-3 py-2.5 text-xs text-ink-500 dark:text-ink-400">
                                    {[...horaire.employeurs, horaire.agents ? `${horaire.agents} agent(s)` : null].filter(Boolean).join(' · ') || '—'}
                                </td>
                                <td className="px-3 py-2.5">
                                    {peutGerer && (
                                        <div className="flex justify-end gap-1">
                                            <button type="button" aria-label={`Modifier ${horaire.nom}`} onClick={() => ouvrir(horaire)} className="rounded-lg p-1.5 text-ink-400 hover:bg-ink-100 hover:text-ink-700 dark:hover:bg-white/10">
                                                <Icon name="pencil" className="h-4 w-4" />
                                            </button>
                                            <button
                                                type="button"
                                                aria-label={`Supprimer ${horaire.nom}`}
                                                onClick={() => confirm(`Supprimer l'horaire « ${horaire.nom} » ?`) && router.delete(routes.personnel.controle.horaire(horaire.id), { preserveScroll: true })}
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
            </Card>

            <Card className="p-4">
                <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Horaire de chaque employeur</h2>
                <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">Suivi par tout son personnel, sauf horaire propre posé sur la fiche de l'agent.</p>
                <div className="mt-4 grid gap-3 sm:grid-cols-2">
                    {employeurs.map((employeur) => (
                        <Champ key={employeur.id} libelle={`${employeur.sigle} — ${employeur.nom}`}>
                            <Select
                                value={employeur.horaireId ?? ''}
                                disabled={!peutGerer}
                                onChange={(event) =>
                                    router.put(
                                        routes.personnel.controle.horaireEmployeur(employeur.id),
                                        { horaire_travail_id: event.target.value || null },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <option value="">Horaire par défaut</option>
                                {horaires.map((horaire) => (
                                    <option key={horaire.id} value={horaire.id}>
                                        {horaire.nom}
                                    </option>
                                ))}
                            </Select>
                        </Champ>
                    ))}
                </div>
            </Card>

            <Modale titre={edite ? `Modifier « ${edite.nom} »` : 'Nouvel horaire'} ouverte={ouvert} onFermer={() => setOuvert(false)}>
                <form onSubmit={envoyer} className="space-y-4">
                    <Champ libelle="Nom" erreur={formulaire.errors.nom}>
                        <Input value={formulaire.data.nom} onChange={(event) => formulaire.setData('nom', event.target.value)} required />
                    </Champ>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Champ libelle="Arrivée" erreur={formulaire.errors.heure_arrivee}>
                            <Input type="time" value={formulaire.data.heure_arrivee} onChange={(event) => formulaire.setData('heure_arrivee', event.target.value)} required />
                        </Champ>
                        <Champ libelle="Départ" erreur={formulaire.errors.heure_depart}>
                            <Input type="time" value={formulaire.data.heure_depart} onChange={(event) => formulaire.setData('heure_depart', event.target.value)} required />
                        </Champ>
                        <Champ libelle="Tolérance (min)" erreur={formulaire.errors.tolerance_minutes}>
                            <Input type="number" min={0} max={240} value={formulaire.data.tolerance_minutes} onChange={(event) => formulaire.setData('tolerance_minutes', Number(event.target.value))} />
                        </Champ>
                    </div>
                    <fieldset>
                        <legend className="mb-1 text-[13px] font-medium text-ink-700 dark:text-ink-200">Jours travaillés</legend>
                        <div className="flex flex-wrap gap-2">
                            {Object.entries(jours).map(([cle, libelle]) => (
                                <label key={cle} className="inline-flex items-center gap-1.5 rounded-lg border border-ink-200 px-2.5 py-1.5 text-sm dark:border-white/10">
                                    <input type="checkbox" checked={formulaire.data.jours_ouvres.includes(Number(cle))} onChange={() => basculerJour(Number(cle))} />
                                    {libelle}
                                </label>
                            ))}
                        </div>
                        {formulaire.errors.jours_ouvres && <p className="mt-1 text-xs font-medium text-red-600">{formulaire.errors.jours_ouvres}</p>}
                    </fieldset>
                    <label className="flex items-center gap-2 text-sm text-ink-700 dark:text-ink-200">
                        <input type="checkbox" checked={formulaire.data.par_defaut} onChange={(event) => formulaire.setData('par_defaut', event.target.checked)} />
                        Horaire par défaut du groupe
                    </label>
                    <div className="flex justify-end gap-2">
                        <Bouton type="button" variante="secondaire" onClick={() => setOuvert(false)}>
                            Annuler
                        </Bouton>
                        <Bouton type="submit" icon="check" disabled={formulaire.processing}>
                            Enregistrer
                        </Bouton>
                    </div>
                </form>
            </Modale>
        </PersonnelLayout>
    );
}
