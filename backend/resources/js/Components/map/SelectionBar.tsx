import { useState } from 'react';
import { formatNumber } from '../../lib/format';
import { http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { CropOption, CropSelection, LandUnit, StatusOption } from '../../types/farm';
import { CompactCropPicker, EMPTY_CROP } from '../CropFields';
import { Button } from '../ui';

interface Props {
    ids: string[];
    units: LandUnit[];
    statuses: StatusOption[];
    crops: CropOption[];
    canEdit: boolean;
    /** Opens the harvest dialog for the selection, when the person may log harvests. */
    onHarvest: (() => void) | null;
    onStage: (() => void) | null;
    /** Opens the desuckering dialog when the selection holds banana mats. */
    onDesucker?: (() => void) | null;
    bulkUrl: string;
    labelsUrl: string;
    /** The report-a-problem page, when the person may report; null hides the link. */
    reportUrl: string | null;
    onClear: () => void;
    onDone: (message: string) => void;
    onError: (error: unknown) => void;
}

/** Actions for plants chosen by drawing around them. */
export default function SelectionBar({ ids, units, statuses, crops, canEdit, onHarvest, onStage, onDesucker = null, bulkUrl, labelsUrl, reportUrl, onClear, onDone, onError }: Props) {
    const { t, locale } = useTranslation();
    const [status, setStatus] = useState('');
    const [unitId, setUnitId] = useState('');
    const [crop, setCrop] = useState<CropSelection>(EMPTY_CROP);
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const count = formatNumber(ids.length, locale);

    const run = async (body: Record<string, unknown>, message: string) => {
        setBusy(true);
        try {
            await http.post(bulkUrl, { ids, ...body });
            onDone(message);
        } catch (error) {
            onError(error);
        } finally {
            setBusy(false);
            setConfirming(false);
        }
    };

    const reportHref = reportUrl && ids.length <= 300 ? `${reportUrl}?${ids.map((id) => `plant_ids[]=${id}`).join('&')}` : null;
    const labelsHref = ids.length <= 500 ? `${labelsUrl}?${ids.map((id) => `ids[]=${id}`).join('&')}` : null;

    return (
        <div className="absolute inset-x-3 bottom-8 z-10 mx-auto max-w-3xl rounded-lg border border-stone-200 bg-white p-3 text-sm shadow-lg" role="region" aria-label={t('selection.title')}>
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{t('selection.count', { count })}</span>
                {labelsHref && (
                    <a href={labelsHref} className="rounded-md border border-stone-300 sf-tap px-3 py-1.5 hover:bg-stone-50">
                        {t('selection.print_labels')}
                    </a>
                )}
                {reportHref && (
                    <a href={reportHref} className="rounded-md border border-red-300 sf-tap px-3 py-1.5 text-red-700 hover:bg-red-50">
                        {t('cases.report_problem')}
                    </a>
                )}
                {onHarvest && <Button onClick={onHarvest}>{t('harvest.log')}</Button>}
                {onStage && <Button onClick={onStage}>{t('stage.record')}</Button>}
                {onDesucker && <Button onClick={onDesucker}>{t('stems.desucker')}</Button>}
                {canEdit && (
                    <>
                        <select aria-label={t('selection.set_status')} value={status} onChange={(e) => setStatus(e.target.value)} className="rounded-md border border-stone-300 px-2 py-1.5">
                            <option value="">{t('selection.set_status')}</option>
                            {statuses.map((s) => (
                                <option key={s.value} value={s.value}>
                                    {s.label}
                                </option>
                            ))}
                        </select>
                        <Button disabled={!status || busy} onClick={() => run({ action: 'status', status }, t('selection.status_changed', { count }))}>
                            {t('selection.apply')}
                        </Button>
                        <select aria-label={t('selection.move_to')} value={unitId} onChange={(e) => setUnitId(e.target.value)} className="max-w-48 rounded-md border border-stone-300 px-2 py-1.5">
                            <option value="">{t('selection.move_to')}</option>
                            {units.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name} · {u.type_label}
                                </option>
                            ))}
                        </select>
                        <Button disabled={!unitId || busy} onClick={() => run({ action: 'land_unit', land_unit_id: unitId }, t('selection.moved', { count }))}>
                            {t('selection.apply')}
                        </Button>
                        {crops.length > 0 && (
                            <span className="inline-flex flex-wrap items-center gap-1.5">
                                <CompactCropPicker crops={crops} value={crop} onChange={setCrop} noneLabel={t('selection.set_crop')} />
                                <Button disabled={!crop.crop_id || busy} onClick={() => run({ action: 'crop', ...crop }, t('selection.crop_changed', { count }))}>
                                    {t('selection.apply')}
                                </Button>
                            </span>
                        )}
                        {confirming ? (
                            <Button variant="danger" disabled={busy} onClick={() => run({ action: 'delete' }, t('selection.deleted', { count }))}>
                                {t('selection.confirm_delete', { count })}
                            </Button>
                        ) : (
                            <Button variant="danger-ghost" onClick={() => setConfirming(true)}>
                                {t('common.delete')}
                            </Button>
                        )}
                    </>
                )}
                <Button variant="ghost" className="ms-auto" onClick={onClear}>
                    {t('selection.clear')}
                </Button>
            </div>
        </div>
    );
}
