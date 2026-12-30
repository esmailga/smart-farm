import { useState, type FormEvent } from 'react';
import { Alert, Button } from '../ui';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';

export interface VisitRequestConfig {
    url: string;
    can_doctor: boolean;
    can_engineer: boolean;
    default_date: string;
    contact_name: string;
    contact_phone: string;
    health_case_id: string | null;
    health_case_ref: string | null;
    land_unit_id: string | null;
    units: { id: string; name: string }[];
    time_slots: { value: string; label: string }[];
    urgencies: { value: string; label: string }[];
    needs: { value: string; label: string }[];
    professionals: Record<string, { id: string; name: string }[]>;
}

interface Props {
    config: VisitRequestConfig | null;
    compact?: boolean;
}

/** Button + modal allowing permitted users to request a physical on-site visit from a platform professional. */
export default function RequestVisitButton({ config, compact = false }: Props) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [type, setType] = useState<'agri_doctor' | 'agri_engineer'>(() => (config?.can_doctor ? 'agri_doctor' : 'agri_engineer'));
    const [preferredDate, setPreferredDate] = useState(() => config?.default_date ?? '');
    const [preferredTime, setPreferredTime] = useState('morning');
    const [urgency, setUrgency] = useState('normal');
    const [landUnitId, setLandUnitId] = useState(() => config?.land_unit_id ?? '');
    const [preferredProfessionalId, setPreferredProfessionalId] = useState('');
    const [needs, setNeeds] = useState<string[]>([]);
    const [contactName, setContactName] = useState(() => config?.contact_name ?? '');
    const [contactPhone, setContactPhone] = useState(() => config?.contact_phone ?? '');
    const [details, setDetails] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [sent, setSent] = useState<string | null>(null);

    if (!config || (!config.can_doctor && !config.can_engineer)) {
        return null;
    }

    const availablePros = config.professionals[type] ?? [];

    const openModal = (initialType?: 'agri_doctor' | 'agri_engineer') => {
        if (initialType) {
            setType(initialType);
            setPreferredProfessionalId('');
        }
        setError(null);
        setOpen(true);
    };

    const toggleNeed = (value: string) => {
        setNeeds((prev) => (prev.includes(value) ? prev.filter((v) => v !== value) : [...prev, value]));
    };

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(null);
        try {
            const res = await http.post<{ id: string; message: string }>(config.url, {
                type,
                preferred_date: preferredDate,
                preferred_time: preferredTime,
                urgency,
                details,
                land_unit_id: landUnitId || null,
                health_case_id: type === 'agri_doctor' ? config.health_case_id : null,
                preferred_professional_id: preferredProfessionalId || null,
                needs: type === 'agri_engineer' ? needs : [],
                contact_name: contactName || null,
                contact_phone: contactPhone || null,
            });
            setSent(res.message);
            setDetails('');
            setOpen(false);
        } catch (err) {
            if (err instanceof HttpError) {
                const first = Object.values(err.errors)[0]?.[0];
                setError(first ?? err.message);
            } else {
                setError(t('visits.failed'));
            }
        } finally {
            setBusy(false);
        }
    };

    const buttonLabel =
        config.can_doctor && !config.can_engineer
            ? t('visits.request_doctor')
            : !config.can_doctor && config.can_engineer
              ? t('visits.request_engineer')
              : t('visits.request_visit');

    return (
        <>
            <button
                type="button"
                onClick={() => openModal(config.can_doctor ? 'agri_doctor' : 'agri_engineer')}
                className={
                    compact
                        ? 'rounded-md border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100'
                        : 'rounded-md border border-emerald-300 bg-emerald-50 sf-tap px-3 py-1.5 text-sm font-medium text-emerald-800 hover:bg-emerald-100'
                }
            >
                {buttonLabel}
            </button>

            {sent && (
                <div className="w-full mt-2">
                    <Alert tone="success">{sent}</Alert>
                </div>
            )}

            {open && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" onClick={() => !busy && setOpen(false)}>
                    <div
                        className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 shadow-xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between gap-2 border-b border-stone-200 pb-3">
                            <div>
                                <h2 className="text-base font-semibold text-stone-900">{t('visits.modal_title')}</h2>
                                {config.health_case_ref && type === 'agri_doctor' && (
                                    <p className="text-xs text-stone-500">
                                        {t('cases.case')} <span dir="ltr">{config.health_case_ref}</span>
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => !busy && setOpen(false)}
                                className="rounded px-2 py-1 text-sm text-stone-500 hover:bg-stone-100"
                            >
                                ✕
                            </button>
                        </div>

                        <form onSubmit={submit} className="mt-4 space-y-3 text-sm">
                            {error && <Alert tone="error">{error}</Alert>}

                            {config.can_doctor && config.can_engineer && (
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.specialist_type')}</label>
                                    <div className="mt-1 grid grid-cols-2 gap-2">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setType('agri_doctor');
                                                setPreferredProfessionalId('');
                                            }}
                                            className={`rounded-md border px-3 py-2 text-xs font-medium ${type === 'agri_doctor' ? 'border-emerald-600 bg-emerald-50 text-emerald-900' : 'border-stone-200 text-stone-700 hover:bg-stone-50'}`}
                                        >
                                            {t('visits.type_doctor')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setType('agri_engineer');
                                                setPreferredProfessionalId('');
                                            }}
                                            className={`rounded-md border px-3 py-2 text-xs font-medium ${type === 'agri_engineer' ? 'border-sky-600 bg-sky-50 text-sky-900' : 'border-stone-200 text-stone-700 hover:bg-stone-50'}`}
                                        >
                                            {t('visits.type_engineer')}
                                        </button>
                                    </div>
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.preferred_date')}</label>
                                    <input
                                        type="date"
                                        required
                                        min={config.default_date}
                                        value={preferredDate}
                                        onChange={(e) => setPreferredDate(e.target.value)}
                                        className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.preferred_time')}</label>
                                    <select
                                        value={preferredTime}
                                        onChange={(e) => setPreferredTime(e.target.value)}
                                        className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                    >
                                        {config.time_slots.map((s) => (
                                            <option key={s.value} value={s.value}>
                                                {s.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.urgency')}</label>
                                    <select
                                        value={urgency}
                                        onChange={(e) => setUrgency(e.target.value)}
                                        className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                    >
                                        {config.urgencies.map((u) => (
                                            <option key={u.value} value={u.value}>
                                                {u.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                {config.units.length > 0 && (
                                    <div>
                                        <label className="block text-xs font-medium text-stone-700">{t('visits.section')}</label>
                                        <select
                                            value={landUnitId}
                                            onChange={(e) => setLandUnitId(e.target.value)}
                                            className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                        >
                                            <option value="">{t('visits.whole_farm')}</option>
                                            {config.units.map((u) => (
                                                <option key={u.id} value={u.id}>
                                                    {u.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}
                            </div>

                            {availablePros.length > 0 && (
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.preferred_professional')}</label>
                                    <select
                                        value={preferredProfessionalId}
                                        onChange={(e) => setPreferredProfessionalId(e.target.value)}
                                        className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                    >
                                        <option value="">{t('visits.any_professional')}</option>
                                        {availablePros.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {type === 'agri_engineer' && config.needs.length > 0 && (
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.needs')}</label>
                                    <div className="mt-1 flex flex-wrap gap-2">
                                        {config.needs.map((n) => (
                                            <label key={n.value} className="flex items-center gap-1.5 rounded border border-stone-200 px-2 py-1 text-xs">
                                                <input type="checkbox" checked={needs.includes(n.value)} onChange={() => toggleNeed(n.value)} />
                                                <span>{n.label}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.contact_name')}</label>
                                    <input
                                        type="text"
                                        maxLength={120}
                                        value={contactName}
                                        onChange={(e) => setContactName(e.target.value)}
                                        className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-medium text-stone-700">{t('visits.contact_phone')}</label>
                                    <input
                                        type="tel"
                                        maxLength={40}
                                        value={contactPhone}
                                        onChange={(e) => setContactPhone(e.target.value)}
                                        className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="block text-xs font-medium text-stone-700">{t('visits.details')}</label>
                                <textarea
                                    required
                                    rows={3}
                                    maxLength={5000}
                                    value={details}
                                    onChange={(e) => setDetails(e.target.value)}
                                    placeholder={t('visits.details_placeholder')}
                                    className="mt-1 w-full rounded-md border border-stone-300 px-2.5 py-1.5 text-sm"
                                />
                            </div>

                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => setOpen(false)}
                                    className="rounded-md border border-stone-300 px-3 py-1.5 text-sm text-stone-700 hover:bg-stone-50"
                                >
                                    {t('common.cancel')}
                                </button>
                                <Button type="submit" disabled={busy}>
                                    {busy ? t('common.saving') : t('visits.submit')}
                                </Button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </>
    );
}
