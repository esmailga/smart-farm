import { useState } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import type { CropOption, CropSelection } from '../../types/farm';
import CropFields from '../CropFields';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

export interface StageResult {
    deviation_days: number | null;
    expected_from: string | null;
    expected_to: string | null;
    plant_count: number;
}

interface Props {
    source: { plantIds: string[] } | { landUnitId: string; name: string };
    crop: CropSelection | null;
    crops: CropOption[];
    url: string;
    onClose: () => void;
    onSaved: (result: StageResult) => void;
}


/** Records the growth stage seen on plants or a whole area; the result is compared with the crop calendar. */
export default function StageDialog({ source, crop, crops, url, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const today = useToday();
    const [selection, setSelection] = useState<CropSelection>(crop ?? { crop_id: null, crop_variety_id: null, rootstock_id: null });
    const [stage, setStage] = useState('');
    const [date, setDate] = useState(today());
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const stages = crops.find((c) => c.id === selection.crop_id)?.stages ?? [];
    const sourceText = 'plantIds' in source ? t('harvest.from_plants', { count: formatNumber(source.plantIds.length, locale) }) : t('harvest.from_area', { name: source.name });

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const result = await http.post<{ observation: StageResult }>(url, {
                observed_on: date,
                growth_stage_id: stage,
                crop_id: selection.crop_id,
                crop_variety_id: selection.crop_variety_id,
                ...('plantIds' in source ? { plant_ids: source.plantIds } : { land_unit_id: source.landUnitId }),
                notes: notes.trim() || null,
            });
            onSaved(result.observation);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const general = errors.plant_ids ?? errors.land_unit_id;

    return (
        <Modal
            open
            onClose={onClose}
            title={t('stage.title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy || !stage}>
                        {busy ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            <p className="text-sm text-stone-600">{sourceText}</p>
            {failed && <Alert>{failed}</Alert>}
            {general && <Alert>{general}</Alert>}
            <CropFields
                crops={crops}
                value={selection}
                onChange={(value) => {
                    setSelection(value);
                    if (value.crop_id !== selection.crop_id) setStage('');
                }}
                errors={errors}
                allowNone={false}
                hideRootstock
            />
            <SelectField label={t('stage.stage')} value={stage} onChange={(e) => setStage(e.target.value)} error={errors.growth_stage_id} disabled={stages.length === 0}>
                <option value="">{stages.length === 0 ? t('stage.choose_crop') : t('stage.choose')}</option>
                {stages.map((s) => (
                    <option key={s.id} value={s.id}>
                        {s.name}
                    </option>
                ))}
            </SelectField>
            <TextField label={t('stage.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.observed_on} />
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

/** One line telling how the recorded stage compares with the calendar. */
export function stageResultText(result: StageResult, t: (key: string, params?: Record<string, string | number>) => string, locale: string): string {
    if (result.deviation_days === null) return t('stage.saved_no_calendar');
    if (result.deviation_days === 0) return t('stage.saved_on_time');
    const days = formatNumber(Math.abs(result.deviation_days), locale);
    const window = result.expected_from && result.expected_to ? { from: formatDate(result.expected_from, locale), to: formatDate(result.expected_to, locale) } : { from: '', to: '' };
    return t(result.deviation_days < 0 ? 'stage.saved_ahead' : 'stage.saved_behind', { days, ...window });
}
