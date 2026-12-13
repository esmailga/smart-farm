import { useState } from 'react';
import { formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { LandUnit, LandUnitTypeOption } from '../../types/farm';
import { Alert, Button, Modal, SelectField } from '../ui';

interface Props {
    open: boolean;
    units: LandUnit[];
    types: LandUnitTypeOption[];
    extensions: string[];
    urls: { plants: string; areas: string; template: string };
    onPreview: (points: [number, number][] | null) => void;
    onClose: () => void;
    onSaved: (message: string) => void;
}

interface PlantPreview {
    total: number;
    valid: number;
    invalid: number;
    errors: { line: number; message: string }[];
    points: [number, number][];
}

/** Import plants (CSV, GeoJSON, KML, KMZ) or areas (GeoJSON, KML, KMZ). Always previews first. */
export default function ImportDialog({ open, units, types, extensions, urls, onPreview, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const [kind, setKind] = useState<'plants' | 'areas'>('plants');
    const [file, setFile] = useState<File | null>(null);
    const [landUnitId, setLandUnitId] = useState('');
    const [areaType, setAreaType] = useState('field');
    const [skipInvalid, setSkipInvalid] = useState(false);
    const [plantPreview, setPlantPreview] = useState<PlantPreview | null>(null);
    const [areaPreview, setAreaPreview] = useState<{ count: number; names: string[] } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const reset = () => {
        setPlantPreview(null);
        setAreaPreview(null);
        setError(null);
        onPreview(null);
    };

    const accepted = kind === 'plants' ? extensions : extensions.filter((e) => !['csv', 'txt'].includes(e));

    const send = async (commit: boolean) => {
        if (!file) return;
        setBusy(true);
        setError(null);
        const form = new FormData();
        form.append('file', file);
        if (commit) form.append('commit', '1');
        if (kind === 'plants') {
            if (landUnitId) form.append('land_unit_id', landUnitId);
            if (skipInvalid) form.append('skip_invalid', '1');
        } else {
            form.append('type', areaType);
            if (landUnitId) form.append('parent_id', landUnitId);
        }
        try {
            if (kind === 'plants') {
                if (commit) {
                    const result = await http.post<{ count: number }>(urls.plants, form);
                    onPreview(null);
                    onSaved(t('import.plants_saved', { count: formatNumber(result.count, locale) }));
                } else {
                    const result = await http.post<PlantPreview>(urls.plants, form);
                    setPlantPreview(result);
                    onPreview(result.points);
                }
            } else if (commit) {
                const result = await http.post<{ created: number }>(urls.areas, form);
                onSaved(t('import.areas_saved', { count: formatNumber(result.created, locale) }));
            } else {
                setAreaPreview(await http.post<{ count: number; names: string[] }>(urls.areas, form));
            }
        } catch (e) {
            setError(e instanceof HttpError && e.status === 422 ? Object.values(e.fieldErrors())[0] ?? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const close = () => {
        reset();
        setFile(null);
        onClose();
    };

    const canSave = kind === 'plants' ? !!plantPreview && plantPreview.valid > 0 && (plantPreview.invalid === 0 || skipInvalid) : !!areaPreview;

    return (
        <Modal
            open={open}
            onClose={close}
            wide
            title={t('import.title')}
            footer={
                <>
                    <Button onClick={close}>{t('common.cancel')}</Button>
                    <Button onClick={() => send(false)} disabled={busy || !file}>
                        {t('import.check')}
                    </Button>
                    <Button variant="primary" onClick={() => send(true)} disabled={busy || !canSave}>
                        {t('import.save')}
                    </Button>
                </>
            }
        >
            <div role="radiogroup" aria-label={t('import.what')} className="flex gap-2">
                {(['plants', 'areas'] as const).map((option) => (
                    <button
                        key={option}
                        type="button"
                        role="radio"
                        aria-checked={kind === option}
                        onClick={() => {
                            setKind(option);
                            reset();
                        }}
                        className={`rounded-md border px-3 py-1.5 text-sm ${kind === option ? 'border-green-700 bg-green-50 text-green-800' : 'border-stone-300'}`}
                    >
                        {option === 'plants' ? t('import.kind_plants') : t('import.kind_areas')}
                    </button>
                ))}
            </div>

            <p className="text-sm text-stone-600">{kind === 'plants' ? t('import.plants_intro') : t('import.areas_intro')}</p>
            {kind === 'plants' && (
                <p className="text-sm">
                    <a href={urls.template} className="text-green-700 hover:underline">
                        {t('import.template')}
                    </a>
                    <span className="ms-2 text-stone-500">{t('import.columns')}</span>
                </p>
            )}

            <div>
                <span className="block text-sm font-medium text-stone-700">{t('import.file')}</span>
                {/* Own button and file name: the browser's file input text would not follow the interface language. */}
                <label className="mt-1 flex cursor-pointer items-center gap-3 rounded-md border border-dashed border-stone-300 px-3 py-2 text-sm hover:border-green-600">
                    <span className="rounded-md bg-stone-100 px-3 py-1 font-medium">{t('import.choose_file')}</span>
                    <span className="truncate text-stone-600">{file ? <bdi>{file.name}</bdi> : t('import.no_file')}</span>
                    <input
                        type="file"
                        className="sr-only"
                        accept={accepted.map((e) => `.${e}`).join(',')}
                        onChange={(e) => {
                            setFile(e.target.files?.[0] ?? null);
                            reset();
                        }}
                    />
                </label>
                <p className="mt-1 text-xs text-stone-500" dir="ltr">
                    {accepted.map((e) => `.${e}`).join(' ')}
                </p>
            </div>

            {kind === 'areas' && (
                <SelectField label={t('import.area_type')} value={areaType} onChange={(e) => setAreaType(e.target.value)}>
                    {types.map((type) => (
                        <option key={type.value} value={type.value}>
                            {type.label}
                        </option>
                    ))}
                </SelectField>
            )}
            <SelectField label={kind === 'plants' ? t('plant.land_unit') : t('land_unit.parent')} value={landUnitId} onChange={(e) => setLandUnitId(e.target.value)}>
                <option value="">{kind === 'plants' ? t('plant.auto_land_unit') : t('land_unit.no_parent')}</option>
                {units.map((u) => (
                    <option key={u.id} value={u.id}>
                        {u.name} · {u.type_label}
                    </option>
                ))}
            </SelectField>

            {error && <Alert>{error}</Alert>}

            {plantPreview && (
                <div className="space-y-2">
                    <Alert tone={plantPreview.invalid ? 'info' : 'success'}>
                        {t('import.plants_preview', {
                            valid: formatNumber(plantPreview.valid, locale),
                            total: formatNumber(plantPreview.total, locale),
                            invalid: formatNumber(plantPreview.invalid, locale),
                        })}
                    </Alert>
                    {plantPreview.errors.length > 0 && (
                        <>
                            <ul className="max-h-40 overflow-y-auto rounded-md border border-stone-200 text-sm">
                                {plantPreview.errors.map((e, i) => (
                                    <li key={i} className="border-b border-stone-100 px-3 py-1 last:border-0">
                                        <span className="font-medium">{t('import.line', { line: formatNumber(e.line, locale) })}</span> {e.message}
                                    </li>
                                ))}
                            </ul>
                            <label className="flex items-center gap-2 text-sm">
                                <input type="checkbox" checked={skipInvalid} onChange={(e) => setSkipInvalid(e.target.checked)} />
                                {t('import.skip_invalid')}
                            </label>
                        </>
                    )}
                </div>
            )}
            {areaPreview && (
                <Alert tone="success">
                    {t('import.areas_preview', { count: formatNumber(areaPreview.count, locale) })}
                    <span className="mt-1 block text-xs">{areaPreview.names.join(locale === 'ar' ? '، ' : ', ')}</span>
                </Alert>
            )}
        </Modal>
    );
}
