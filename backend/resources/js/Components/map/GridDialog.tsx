import { useState } from 'react';
import { formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { CropOption, CropSelection, Geometry, LandUnit, Option } from '../../types/farm';
import CropFields, { EMPTY_CROP } from '../CropFields';
import { Alert, Button, Modal, SelectField, TextField } from '../ui';

interface Props {
    open: boolean;
    /** Fill this unit's shape... */
    unit: LandUnit | null;
    /** ...or a polygon drawn just for the grid. */
    geometry: Geometry | null;
    patterns: Option[];
    crops: CropOption[];
    url: string;
    onPreview: (points: [number, number][] | null) => void;
    onClose: () => void;
    onSaved: (count: number) => void;
}

/** Plants a whole orchard from row and tree spacing. Shows a preview on the map before saving. */
export default function GridDialog({ open, unit, geometry, patterns, crops, url, onPreview, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const [data, setData] = useState({ row_spacing: '6', plant_spacing: '5', bearing: '0', margin: '2', pattern: 'rectangular', create_rows: true, planted_at: '' });
    const [crop, setCrop] = useState<CropSelection>(EMPTY_CROP);
    const [preview, setPreview] = useState<{ count: number; rows: number } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const change = (field: keyof typeof data, value: string | boolean) => {
        setData({ ...data, [field]: value });
        setPreview(null);
        onPreview(null);
    };

    const payload = (commit: boolean) => ({
        ...(unit ? { land_unit_id: unit.id } : { geometry }),
        row_spacing: Number(data.row_spacing),
        plant_spacing: Number(data.plant_spacing),
        bearing: Number(data.bearing || 0),
        margin: Number(data.margin || 0),
        pattern: data.pattern,
        create_rows: data.create_rows,
        planted_at: data.planted_at || null,
        ...crop,
        commit,
    });

    const run = async (commit: boolean) => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            if (commit) {
                const result = await http.post<{ count: number }>(url, payload(true));
                onPreview(null);
                onSaved(result.count);
            } else {
                const result = await http.post<{ count: number; rows: number; points: [number, number][] }>(url, payload(false));
                setPreview({ count: result.count, rows: result.rows });
                onPreview(result.points);
            }
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const close = () => {
        onPreview(null);
        onClose();
    };

    const otherError = errors.geometry ?? errors.land_unit_id ?? errors.plants;

    return (
        <Modal
            open={open}
            onClose={close}
            title={unit ? t('grid.title_unit', { name: unit.name }) : t('grid.title')}
            footer={
                <>
                    <Button onClick={close}>{t('common.cancel')}</Button>
                    <Button onClick={() => run(false)} disabled={busy}>
                        {t('grid.preview')}
                    </Button>
                    <Button variant="primary" onClick={() => run(true)} disabled={busy || !preview}>
                        {preview ? t('grid.save', { count: formatNumber(preview.count, locale) }) : t('grid.save_disabled')}
                    </Button>
                </>
            }
        >
            <p className="text-sm text-stone-600">{t('grid.intro')}</p>
            {unit && unit.plants > 0 && <Alert tone="info">{t('grid.already_planted', { count: formatNumber(unit.plants, locale) })}</Alert>}
            {failed && <Alert>{failed}</Alert>}
            {otherError && <Alert>{otherError}</Alert>}
            <div className="grid grid-cols-2 gap-3">
                <TextField label={t('grid.row_spacing')} type="number" min={0.2} step="0.1" inputMode="decimal" value={data.row_spacing} onChange={(e) => change('row_spacing', e.target.value)} error={errors.row_spacing} />
                <TextField label={t('grid.plant_spacing')} type="number" min={0.1} step="0.1" inputMode="decimal" value={data.plant_spacing} onChange={(e) => change('plant_spacing', e.target.value)} error={errors.plant_spacing} />
                <TextField label={t('grid.bearing')} type="number" min={0} max={360} step="1" inputMode="decimal" value={data.bearing} onChange={(e) => change('bearing', e.target.value)} error={errors.bearing} hint={t('grid.bearing_hint')} />
                <TextField label={t('grid.margin')} type="number" min={0} step="0.5" inputMode="decimal" value={data.margin} onChange={(e) => change('margin', e.target.value)} error={errors.margin} hint={t('grid.margin_hint')} />
            </div>
            <SelectField label={t('grid.pattern')} value={data.pattern} onChange={(e) => change('pattern', e.target.value)} error={errors.pattern}>
                {patterns.map((pattern) => (
                    <option key={pattern.value} value={pattern.value}>
                        {pattern.label}
                    </option>
                ))}
            </SelectField>
            <CropFields crops={crops} value={crop} onChange={setCrop} errors={errors} />
            <TextField label={t('plant.planted_at')} type="date" value={data.planted_at} onChange={(e) => change('planted_at', e.target.value)} error={errors.planted_at} />
            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={data.create_rows} onChange={(e) => change('create_rows', e.target.checked)} />
                {t('grid.create_rows')}
            </label>
            {preview && (
                <Alert tone="success">
                    {t('grid.preview_result', { count: formatNumber(preview.count, locale), rows: formatNumber(preview.rows, locale) })}
                </Alert>
            )}
        </Modal>
    );
}
