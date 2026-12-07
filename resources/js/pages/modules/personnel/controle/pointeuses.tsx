import { router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import Icon from '@/components/icon';
import { Alert, Card, Input, Select, Textarea } from '@/components/ui';
import PersonnelLayout from '@/layouts/personnel-layout';
import { cn, routes } from '@/lib/utils';
import type { SharedProps } from '@/types';
import { Bouton, Champ, Entete, Modale, Tableau, Vide } from '../parts';

interface Pointeuse {
    id: number;
    nom: string;
    modele: string | null;
    numeroSerie: string | null;
    employeurId: number | null;
    employeur: string | null;
    adresseLocale: string | null;
    actif: boolean;
    enLigne: boolean;
    dernierContact: string | null;
    derniereIp: string | null;
    dernierSerial: number | null;
    url: string | null;
    badgeagesDuJour: number;
}

interface Orphelin {
    id: number;
    pointeuse: string | null;
    numeroEmploye: string | null;
    numeroCarte: string | null;
    horodatage: string | null;
    mode: string | null;
    passages: number;
}

interface Props {
    pointeuses: Pointeuse[];
    orphelins: Orphelin[];
    agents: { id: number; nom: string; matricule: string | null; numero: string }[];
    employeurs: { id: number; sigle: string }[];
    estPilote: boolean;
    reglages: { reseaux: string; reseauxEnv: string[]; proposerRetenue: boolean } | null;
    votreAdresse: string | null;
    votreAdresseAutorisee: boolean;
    reseauConfigure: boolean;
    peutGerer: boolean;
}

const vide = { nom: '', modele: 'DS-K1T321MFWX', numero_serie: '', employeur_id: '', adresse_locale: '', actif: true };

/** L'adresse de réception, à copier dans l'appareil (HTTP Listening). */
function AdresseACopier({ url }: { url: string }) {
    const [copie, setCopie] = useState(false);

    return (
        <div className="mt-2 flex items-center gap-2">
            <code className="min-w-0 flex-1 truncate rounded-lg bg-ink-50 px-2.5 py-1.5 text-xs text-ink-700 dark:bg-white/5 dark:text-ink-200" title={url}>
                {url}
            </code>
            <button
                type="button"
                onClick={() => {
                    navigator.clipboard?.writeText(url);
                    setCopie(true);
                    window.setTimeout(() => setCopie(false), 2000);
                }}
                className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-ink-200 px-2.5 py-1.5 text-xs font-medium text-ink-700 hover:bg-ink-50 dark:border-white/10 dark:text-ink-200 dark:hover:bg-white/5"
            >
                <Icon name={copie ? 'check' : 'copy'} className="h-3.5 w-3.5" />
                {copie ? 'Copiée' : 'Copier'}
            </button>
        </div>
    );
}

/**
 * Les pointeuses : leur adresse de réception, leur dernier signe de vie, et
 * les passages restés sans titulaire — un numéro que personne ne porte encore
 * dans le portail, qu'on attribue ici d'un geste.
 */
export default function Pointeuses({
    pointeuses,
    orphelins,
    agents,
    employeurs,
    estPilote,
    reglages,
    votreAdresse,
    votreAdresseAutorisee,
    reseauConfigure,
    peutGerer,
}: Props) {
    const { errors } = usePage<SharedProps & { errors: Record<string, string> }>().props;
    const [edite, setEdite] = useState<Pointeuse | null>(null);
    const [ouvert, setOuvert] = useState(false);
    const [choix, setChoix] = useState<Record<number, string>>({});
    const formulaire = useForm(vide);
    const reglage = useForm({ reseaux: reglages?.reseaux ?? '', proposer_retenue: reglages?.proposerRetenue ?? false });

    const ouvrir = (pointeuse: Pointeuse | null) => {
        setEdite(pointeuse);
        formulaire.clearErrors();
        formulaire.setData(
            pointeuse
                ? {
                      nom: pointeuse.nom,
                      modele: pointeuse.modele ?? '',
                      numero_serie: pointeuse.numeroSerie ?? '',
                      employeur_id: pointeuse.employeurId ? String(pointeuse.employeurId) : '',
                      adresse_locale: pointeuse.adresseLocale ?? '',
                      actif: pointeuse.actif,
                  }
                : vide,
        );
        setOuvert(true);
    };

    const envoyer = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => setOuvert(false) };

        if (edite) {
            formulaire.put(routes.personnel.controle.pointeuse(edite.id), options);
        } else {
            formulaire.post(routes.personnel.controle.pointeuses, options);
        }
    };

    return (
        <PersonnelLayout
            title="Pointeuses"
            peutGerer={peutGerer}
            entete={
                <Entete titre="Pointeuses" sous="Les appareils qui envoient leurs passages au portail.">
                    <Bouton icon="plus" onClick={() => ouvrir(null)}>
                        Ajouter une pointeuse
                    </Bouton>
                </Entete>
            }
        >
            {errors?.associer && <Alert tone="danger">{errors.associer}</Alert>}

            {pointeuses.length === 0 ? (
                <Card className="p-4">
                    <Vide message="Aucune pointeuse enregistrée. Ajoutez-en une pour obtenir son adresse de réception." icon="monitor" />
                </Card>
            ) : (
                <div className="grid gap-4 lg:grid-cols-2">
                    {pointeuses.map((pointeuse) => (
                        <Card key={pointeuse.id} className="p-5">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <h2 className="flex items-center gap-2 font-semibold text-ink-900 dark:text-white">
                                        <span
                                            className={cn('h-2.5 w-2.5 rounded-full', !pointeuse.actif ? 'bg-ink-300' : pointeuse.enLigne ? 'bg-emerald-500' : 'bg-amber-500')}
                                            aria-hidden
                                        />
                                        {pointeuse.nom}
                                    </h2>
                                    <p className="text-xs text-ink-500 dark:text-ink-400">
                                        {[pointeuse.modele, pointeuse.numeroSerie && `n° ${pointeuse.numeroSerie}`, pointeuse.employeur ?? 'tout le groupe']
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                <div className="flex shrink-0 gap-1">
                                    <button type="button" aria-label={`Modifier ${pointeuse.nom}`} onClick={() => ouvrir(pointeuse)} className="rounded-lg p-1.5 text-ink-400 hover:bg-ink-100 hover:text-ink-700 dark:hover:bg-white/10">
                                        <Icon name="pencil" className="h-4 w-4" />
                                    </button>
                                    <button
                                        type="button"
                                        aria-label={`Retirer ${pointeuse.nom}`}
                                        onClick={() => confirm(`Retirer « ${pointeuse.nom} » ? Ses passages restent dans l'historique.`) && router.delete(routes.personnel.controle.pointeuse(pointeuse.id), { preserveScroll: true })}
                                        className="rounded-lg p-1.5 text-ink-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                    >
                                        <Icon name="trash" className="h-4 w-4" />
                                    </button>
                                </div>
                            </div>

                            <dl className="mt-3 grid grid-cols-2 gap-2 text-xs">
                                <div>
                                    <dt className="text-ink-400">Dernier contact</dt>
                                    <dd className="text-ink-800 dark:text-ink-100">
                                        {pointeuse.dernierContact ?? 'jamais'}
                                        {pointeuse.derniereIp && <span className="text-ink-400"> · {pointeuse.derniereIp}</span>}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-ink-400">Passages aujourd'hui</dt>
                                    <dd className="text-ink-800 dark:text-ink-100">
                                        {pointeuse.badgeagesDuJour} · dernier n° {pointeuse.dernierSerial ?? '—'}
                                    </dd>
                                </div>
                            </dl>

                            {!pointeuse.actif && <p className="mt-3 text-xs font-medium text-amber-700">Désactivée : ses envois sont refusés.</p>}

                            {pointeuse.url && (
                                <div className="mt-3">
                                    <p className="text-[11px] uppercase tracking-wide text-ink-400">Adresse de réception (HTTP Listening)</p>
                                    <AdresseACopier url={pointeuse.url} />
                                    <button
                                        type="button"
                                        onClick={() =>
                                            confirm('Générer une nouvelle adresse ? L’ancienne sera refusée aussitôt : il faudra la remplacer dans l’appareil.') &&
                                            router.post(routes.personnel.controle.pointeuseJeton(pointeuse.id), {}, { preserveScroll: true })
                                        }
                                        className="mt-2 inline-flex items-center gap-1 text-xs text-ink-500 hover:text-ink-900 dark:text-ink-400 dark:hover:text-white"
                                    >
                                        <Icon name="refresh" className="h-3.5 w-3.5" />
                                        Générer une nouvelle adresse
                                    </button>
                                </div>
                            )}
                        </Card>
                    ))}
                </div>
            )}

            <Card className="p-4">
                <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Numéros inconnus</h2>
                <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                    Des passages dont le numéro ne correspond à personne. Désignez l'agent : le numéro lui est attribué et ses passages le suivent.
                </p>
                <div className="mt-3">
                    {orphelins.length === 0 ? (
                        <Vide message="Tous les passages sont rattachés à quelqu'un." icon="check" />
                    ) : (
                        <Tableau entetes={['Numéro', 'Dernier passage', 'Passages', 'Agent', '']}>
                            {orphelins.map((orphelin) => (
                                <tr key={orphelin.id}>
                                    <td className="px-3 py-2.5 font-medium tabular-nums text-ink-900 dark:text-white">
                                        {orphelin.numeroEmploye ?? `carte ${orphelin.numeroCarte}`}
                                    </td>
                                    <td className="px-3 py-2.5 text-xs text-ink-600 dark:text-ink-300">
                                        {orphelin.horodatage}
                                        {orphelin.pointeuse && <span className="text-ink-400"> · {orphelin.pointeuse}</span>}
                                    </td>
                                    <td className="px-3 py-2.5 tabular-nums">{orphelin.passages}</td>
                                    <td className="px-3 py-2.5">
                                        <Select value={choix[orphelin.id] ?? ''} onChange={(event) => setChoix({ ...choix, [orphelin.id]: event.target.value })} aria-label="Agent à associer">
                                            <option value="">Choisir…</option>
                                            {agents.map((agent) => (
                                                <option key={agent.id} value={agent.id}>
                                                    {agent.nom} {agent.matricule ? `(${agent.matricule})` : ''}
                                                </option>
                                            ))}
                                        </Select>
                                    </td>
                                    <td className="px-3 py-2.5 text-right">
                                        <Bouton
                                            variante="secondaire"
                                            disabled={!choix[orphelin.id]}
                                            onClick={() => router.post(routes.personnel.controle.associer(orphelin.id), { user_id: choix[orphelin.id] }, { preserveScroll: true })}
                                        >
                                            Associer
                                        </Bouton>
                                    </td>
                                </tr>
                            ))}
                        </Tableau>
                    )}
                </div>
            </Card>

            <Card className="p-4">
                <h2 className="text-sm font-semibold text-ink-900 dark:text-white">Pointage manuel depuis le portail</h2>
                <p className="mt-0.5 text-xs text-ink-500 dark:text-ink-400">
                    Le bouton « Pointer » du tableau de bord n'est accepté que depuis le réseau de l'établissement.
                </p>
                <p className={cn('mt-3 text-sm', votreAdresseAutorisee ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300')}>
                    Vous êtes vu depuis l'adresse <code className="font-semibold">{votreAdresse ?? 'inconnue'}</code> :{' '}
                    {votreAdresseAutorisee ? 'le pointage y est permis.' : 'le pointage y est refusé.'}
                    {!reseauConfigure && ' Aucun réseau n’est encore déclaré.'}
                </p>

                {estPilote && reglages ? (
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            reglage.put(routes.personnel.controle.reglages, { preserveScroll: true });
                        }}
                        className="mt-4 space-y-4"
                    >
                        <Champ
                            libelle="Adresses et plages autorisées"
                            erreur={reglage.errors.reseaux}
                            aide="Une par ligne : l'adresse IP publique de sortie du site, ou une plage CIDR (IPv4 ou IPv6)."
                        >
                            <Textarea rows={3} value={reglage.data.reseaux} onChange={(event) => reglage.setData('reseaux', event.target.value)} placeholder={'203.0.113.10\n2001:db8::/48'} />
                        </Champ>
                        {reglages.reseauxEnv.length > 0 && (
                            <p className="text-xs text-ink-500 dark:text-ink-400">Déjà déclarées dans le .env du serveur : {reglages.reseauxEnv.join(', ')}.</p>
                        )}
                        <label className="flex items-start gap-2 text-sm text-ink-700 dark:text-ink-200">
                            <input type="checkbox" className="mt-0.5" checked={reglage.data.proposer_retenue} onChange={(event) => reglage.setData('proposer_retenue', event.target.checked)} />
                            <span>
                                Proposer une retenue pour absences non justifiées sur les brouillons de bulletin
                                <span className="block text-xs text-ink-500 dark:text-ink-400">
                                    Rien n'est jamais retenu d'office : le gestionnaire de paie l'accepte bulletin par bulletin.
                                </span>
                            </span>
                        </label>
                        <div className="flex justify-end">
                            <Bouton type="submit" icon="check" disabled={reglage.processing}>
                                Enregistrer les réglages
                            </Bouton>
                        </div>
                    </form>
                ) : (
                    <p className="mt-3 text-xs text-ink-500 dark:text-ink-400">Les réseaux autorisés se règlent par la DRH ou un administrateur.</p>
                )}
            </Card>

            <Modale titre={edite ? `Modifier « ${edite.nom} »` : 'Ajouter une pointeuse'} ouverte={ouvert} onFermer={() => setOuvert(false)}>
                <form onSubmit={envoyer} className="space-y-4">
                    <Champ libelle="Nom" erreur={formulaire.errors.nom} aide="Là où elle est posée : « Entrée IUM », « Annexe Bonamoussadi »…">
                        <Input value={formulaire.data.nom} onChange={(event) => formulaire.setData('nom', event.target.value)} required />
                    </Champ>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Champ libelle="Modèle" erreur={formulaire.errors.modele}>
                            <Input value={formulaire.data.modele} onChange={(event) => formulaire.setData('modele', event.target.value)} />
                        </Champ>
                        <Champ libelle="Numéro de série" erreur={formulaire.errors.numero_serie}>
                            <Input value={formulaire.data.numero_serie} onChange={(event) => formulaire.setData('numero_serie', event.target.value)} />
                        </Champ>
                    </div>
                    <Champ libelle="Employeur / site" erreur={formulaire.errors.employeur_id}>
                        <Select value={formulaire.data.employeur_id} onChange={(event) => formulaire.setData('employeur_id', event.target.value)}>
                            {estPilote && <option value="">Tout le groupe</option>}
                            {!estPilote && <option value="">Choisir…</option>}
                            {employeurs.map((employeur) => (
                                <option key={employeur.id} value={employeur.id}>
                                    {employeur.sigle}
                                </option>
                            ))}
                        </Select>
                    </Champ>
                    <Champ
                        libelle="Adresse locale (facultative)"
                        erreur={formulaire.errors.adresse_locale}
                        aide="Pour le rattrapage depuis le site, ex. https://192.168.1.64 — le mot de passe reste dans le .env."
                    >
                        <Input value={formulaire.data.adresse_locale} onChange={(event) => formulaire.setData('adresse_locale', event.target.value)} />
                    </Champ>
                    {edite && (
                        <label className="flex items-center gap-2 text-sm text-ink-700 dark:text-ink-200">
                            <input type="checkbox" checked={formulaire.data.actif} onChange={(event) => formulaire.setData('actif', event.target.checked)} />
                            Active (décochée : ses envois sont refusés)
                        </label>
                    )}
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
