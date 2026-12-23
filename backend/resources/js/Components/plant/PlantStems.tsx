import { router } from '@inertiajs/react';
import { useState } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import type { Option } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

export interface StemRow {
    id: string;
    number: number;
    label: string;
    role: string | null;
    role_label: string | null;
    previous_role_label: string | null;
    sucker_type: string | null;
    sucker_type_label: string | null;
    appeared_on: string | null;
    stage: string;
    stage_label: string;
    bunch_emerged_on: string | null;
    hands: number | null;
    fingers: number | null;
    harvested_on: string | null;
    bunch_weight_kg: number | null;
    harvest_cancelled: boolean;
    removed_on: string | null;
    removal_reason: string | null;
    removal_reason_label: string | null;
    notes: string | null;
    urls: { update: string; remove: string; restore: string };
}

export interface PlantStemsData {
    max: number;
    standing: StemRow[];
    removed: StemRow[];
    can_undo: boolean;
    last_desuckering: { done_on: string; removed_count: number | null } | null;
    options: { roles: Option[]; stages: Option[]; sucker_types: Option[]; removal_reasons: Option[] };
    urls: { add: string; undo: string; desucker: string };
}

interface Props {
    data: PlantStemsData;
    canRecord: boolean;
    /** Opens the harvest dialog for these stems; null when the person may not log harvests. */
    onHarvest: ((stems: StemRow[]) => void) | null;
    onDesucker: (() => void) | null;
}

const STAGE_TONE: Record<string, string> = {
    growing: 'bg-green-100 text-green-800',
    bunch_emerged: 'bg-yellow-100 text-yellow-900',
    ready: 'bg-orange-100 text-orange-900',
    harvested: 'bg-stone-100 text-stone-700',
};


type Editing = { mode: 'add' } | { mode: 'edit'; stem: StemRow } | { mode: 'remove'; stem: StemRow };

/** The stems (pseudostems) of a banana mat on the plant card: each bears one bunch and is then cut. */
export default function PlantStems({ data, canRecord, onHarvest, onDesucker }: Props) {
    const { t, locale } = useTranslation();
    const [editing, setEditing] = useState<Editing | null>(null);
    const [showRemoved, setShowRemoved] = useState(false);
    const [failed, setFailed] = useState<string | null>(null);
    const full = data.standing.length >= data.max;
    const reload = () => router.reload({ only: ['stems', 'timeline', 'plant', 'fruit'] });

    const post = async (url: string) => {
        setFailed(null);
        try {
            await http.post(url);
            reload();
        } catch (error) {
            setFailed(error instanceof HttpError && error.status === 422 ? (Object.values(error.fieldErrors())[0] ?? t('common.error')) : t('common.error'));
        }
    };

    const bunchLine = (stem: StemRow) => {
        const parts = [
            stem.bunch_emerged_on ? t('stems.bunch_out_on', { date: formatDate(stem.bunch_emerged_on, locale) }) : null,
            stem.hands !== null ? t('stems.hands_value', { count: formatNumber(stem.hands, locale) }) : null,
            stem.fingers !== null ? t('stems.fingers_value', { count: formatNumber(stem.fingers, locale) }) : null,
        ].filter(Boolean);
        return parts.length ? parts.join(' · ') : null;
    };

    return (
        <section className="mt-6" aria-labelledby="plant-stems">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="plant-stems" className="text-lg font-semibold">
                        {t('stems.section')}
                    </h2>
                    <p className="text-xs text-stone-500">{t('stems.count', { standing: formatNumber(data.standing.length, locale), max: formatNumber(data.max, locale) })}</p>
                </div>
                {canRecord && (
                    <div className="flex flex-wrap gap-1.5">
                        <Button onClick={() => setEditing({ mode: 'add' })} disabled={full} title={full ? t('stems.full') : undefined}>
                            {t('stems.add')}
                        </Button>
                        {onDesucker && <Button onClick={onDesucker}>{t('stems.desucker')}</Button>}
                        {data.can_undo && <Button onClick={() => post(data.urls.undo)}>{t('stems.undo_move_up')}</Button>}
                    </div>
                )}
            </div>
            <p className="mt-1 text-xs text-stone-500">{t('stems.explain')}</p>
            {failed && <Alert>{failed}</Alert>}
            {data.last_desuckering && (
                <p className="mt-1 text-xs text-stone-600">
                    {data.last_desuckering.removed_count !== null
                        ? t('stems.last_desucker_count', { date: formatDate(data.last_desuckering.done_on, locale), count: formatNumber(data.last_desuckering.removed_count, locale) })
                        : t('stems.last_desucker', { date: formatDate(data.last_desuckering.done_on, locale) })}
                </p>
            )}

            {data.standing.length === 0 ? (
                <p className="mt-2 text-sm text-stone-500">{t('stems.none')}</p>
            ) : (
                <ul className="mt-2 grid gap-2 sm:grid-cols-2">
                    {data.standing.map((stem) => (
                        <li key={stem.id} className="rounded-lg border border-stone-200 p-3 text-sm">
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <p className="font-semibold">{stem.role_label ?? t('stems.extra')}</p>
                                    <p className="text-xs text-stone-500">
                                        {t('stems.number', { number: stem.number })}
                                        {stem.sucker_type_label && ` · ${stem.sucker_type_label}`}
                                        {stem.previous_role_label && ` · ${t('stems.was', { role: stem.previous_role_label })}`}
                                    </p>
                                </div>
                                <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${STAGE_TONE[stem.stage] ?? STAGE_TONE.growing}`}>{stem.stage_label}</span>
                            </div>
                            {stem.appeared_on && <p className="mt-1 text-xs text-stone-600">{t('stems.appeared_on', { date: formatDate(stem.appeared_on, locale) })}</p>}
                            {bunchLine(stem) && <p className="mt-1 text-xs text-stone-700">{bunchLine(stem)}</p>}
                            {stem.notes && <p className="mt-1 whitespace-pre-line text-xs text-stone-600">{stem.notes}</p>}
                            {canRecord && (
                                <div className="mt-2 flex flex-wrap gap-1">
                                    <Button variant="ghost" className="!px-2 !py-1 text-xs" onClick={() => setEditing({ mode: 'edit', stem })}>
                                        {t('common.edit')}
                                    </Button>
                                    {onHarvest && (stem.stage === 'bunch_emerged' || stem.stage === 'ready') && (
                                        <Button variant="ghost" className="!px-2 !py-1 text-xs" onClick={() => onHarvest([stem])}>
                                            {t('stems.harvest_bunch')}
                                        </Button>
                                    )}
                                    <Button variant="danger-ghost" className="!px-2 !py-1 text-xs" onClick={() => setEditing({ mode: 'remove', stem })}>
                                        {t('stems.take_off')}
                                    </Button>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {data.removed.length > 0 && (
                <div className="mt-3">
                    <button type="button" className="sf-link" onClick={() => setShowRemoved(!showRemoved)} aria-expanded={showRemoved}>
                        {showRemoved ? t('stems.hide_removed') : t('stems.show_removed', { count: formatNumber(data.removed.length, locale) })}
                    </button>
                    {showRemoved && (
                        <ul className="mt-1 divide-y divide-stone-100 text-sm">
                            {data.removed.map((stem) => (
                                <li key={stem.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                                    <span>
                                        {stem.label}
                                        <span className="text-stone-500">
                                            {' · '}
                                            {stem.removal_reason_label}
                                            {stem.removed_on && ` · ${formatDate(stem.removed_on, locale)}`}
                                            {stem.bunch_weight_kg !== null && ` · ${t('stems.kg', { value: formatNumber(stem.bunch_weight_kg, locale, 1) })}`}
                                        </span>
                                    </span>
                                    {canRecord && stem.removal_reason !== 'harvested' && !full && (
                                        <Button variant="ghost" className="!px-2 !py-1 text-xs" onClick={() => post(stem.urls.restore)}>
                                            {t('stems.put_back')}
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            {editing && editing.mode !== 'remove' && <StemForm data={data} stem={editing.mode === 'edit' ? editing.stem : null} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload(); }} />}
            {editing && editing.mode === 'remove' && <RemoveForm data={data} stem={editing.stem} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload(); }} />}
        </section>
    );
}

/** Adds a sucker kept on the mat, or changes a stem (place, stage, bunch). */
function StemForm({ data, stem, onClose, onSaved }: { data: PlantStemsData; stem: StemRow | null; onClose: () => void; onSaved: () => void }) {
    const { t } = useTranslation();
    const today = useToday();
    const [role, setRole] = useState(stem?.role ?? '');
    const [suckerType, setSuckerType] = useState(stem?.sucker_type ?? '');
    const [appeared, setAppeared] = useState(stem?.appeared_on ?? (stem ? '' : today()));
    const [stage, setStage] = useState(stem?.stage ?? 'growing');
    const [bunchOn, setBunchOn] = useState(stem?.bunch_emerged_on ?? '');
    const [hands, setHands] = useState(stem?.hands?.toString() ?? '');
    const [fingers, setFingers] = useState(stem?.fingers?.toString() ?? '');
    const [notes, setNotes] = useState(stem?.notes ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const bunch = stage === 'bunch_emerged' || stage === 'ready';

    const save = async () => {
        setBusy(true);
        setErrors({});
        const body = {
            role: role || null,
            sucker_type: suckerType || null,
            appeared_on: appeared || null,
            stage,
            bunch_emerged_on: bunch ? bunchOn || null : null,
            hands: bunch && hands !== '' ? Number(hands) : null,
            fingers: bunch && fingers !== '' ? Number(fingers) : null,
            notes: notes.trim() || null,
        };
        try {
            if (stem) await http.patch(stem.urls.update, body);
            else await http.post(data.urls.add, body);
            onSaved();
        } catch (error) {
            setErrors(error instanceof HttpError && error.status === 422 ? error.fieldErrors() : { stem: t('common.error') });
        } finally {
            setBusy(false);
        }
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={stem ? stem.label : t('stems.add_title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy}>
                        {busy ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            {errors.stem && <Alert>{errors.stem}</Alert>}
            <div className="grid grid-cols-2 gap-3">
                <SelectField label={t('stems.role')} hint={stem ? t('stems.role_swap_hint') : t('stems.role_hint')} value={role} onChange={(e) => setRole(e.target.value)} error={errors.role}>
                    <option value="">{stem ? t('stems.extra') : t('stems.role_auto')}</option>
                    {data.options.roles.map((r) => (
                        <option key={r.value} value={r.value}>
                            {r.label}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('stems.sucker_type')} hint={t('stems.sucker_type_hint')} value={suckerType} onChange={(e) => setSuckerType(e.target.value)} error={errors.sucker_type}>
                    <option value="">{t('common.none')}</option>
                    {data.options.sucker_types.map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('stems.appeared')} type="date" max={today()} value={appeared} onChange={(e) => setAppeared(e.target.value)} error={errors.appeared_on} />
                <SelectField label={t('stems.stage')} value={stage} onChange={(e) => setStage(e.target.value)} error={errors.stage}>
                    {data.options.stages.map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </SelectField>
            </div>
            {bunch && (
                <div className="grid grid-cols-3 gap-3 rounded-md border border-yellow-200 bg-yellow-50/50 p-2">
                    <TextField label={t('stems.bunch_emerged')} type="date" max={today()} value={bunchOn} onChange={(e) => setBunchOn(e.target.value)} error={errors.bunch_emerged_on} />
                    <TextField label={t('stems.hands')} type="number" min={1} max={30} value={hands} onChange={(e) => setHands(e.target.value)} error={errors.hands} />
                    <TextField label={t('stems.fingers')} type="number" min={1} max={500} value={fingers} onChange={(e) => setFingers(e.target.value)} error={errors.fingers} />
                </div>
            )}
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} rows={2} />
        </Modal>
    );
}

/** Takes a stem off the mat: cut out, died or blew over. */
function RemoveForm({ data, stem, onClose, onSaved }: { data: PlantStemsData; stem: StemRow; onClose: () => void; onSaved: () => void }) {
    const { t } = useTranslation();
    const today = useToday();
    const [reason, setReason] = useState(data.options.removal_reasons[0]?.value ?? 'desuckered');
    const [date, setDate] = useState(today());
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const save = async () => {
        setBusy(true);
        setErrors({});
        try {
            await http.post(stem.urls.remove, { reason, removed_on: date, notes: notes.trim() || null });
            onSaved();
        } catch (error) {
            setErrors(error instanceof HttpError && error.status === 422 ? error.fieldErrors() : { stem: t('common.error') });
        } finally {
            setBusy(false);
        }
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={t('stems.take_off_title', { stem: stem.label })}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="danger" onClick={save} disabled={busy}>
                        {busy ? t('common.saving') : t('stems.take_off')}
                    </Button>
                </>
            }
        >
            {errors.stem && <Alert>{errors.stem}</Alert>}
            {stem.role === 'mother' && <Alert tone="info">{t('stems.take_off_mother')}</Alert>}
            <p className="text-xs text-stone-500">{t('stems.take_off_harvest_hint')}</p>
            <div className="grid grid-cols-2 gap-3">
                <SelectField label={t('stems.reason')} value={reason} onChange={(e) => setReason(e.target.value)} error={errors.reason}>
                    {data.options.removal_reasons.map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('stems.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.removed_on} />
            </div>
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} rows={2} />
        </Modal>
    );
}
