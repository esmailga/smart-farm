import { useId } from 'react';
import { useTranslation } from '../lib/i18n';
import type { CropOption, CropSelection } from '../types/farm';
import { CropIcon } from './CropIcon';
import { SelectField } from './ui';

interface Props {
    crops: CropOption[];
    value: CropSelection;
    onChange: (value: CropSelection) => void;
    errors?: Record<string, string | undefined>;
    /** Offer "no crop" (plant form) or require a choice (bulk change). */
    allowNone?: boolean;
    /** Harvests record crop and variety only. */
    hideRootstock?: boolean;
}

export const EMPTY_CROP: CropSelection = { crop_id: null, crop_variety_id: null, rootstock_id: null };

/**
 * Crop picker with artwork, then variety and rootstock of the chosen crop.
 * Hidden catalogue items are offered only when already chosen.
 */
export default function CropFields({ crops, value, onChange, errors = {}, allowNone = true, hideRootstock = false }: Props) {
    const { t } = useTranslation();
    const legendId = useId();
    const offered = crops.filter((c) => c.active || c.id === value.crop_id);
    const crop = crops.find((c) => c.id === value.crop_id) ?? null;
    const varieties = crop?.varieties.filter((v) => v.active || v.id === value.crop_variety_id) ?? [];
    const rootstocks = crop?.rootstocks.filter((r) => r.active || r.id === value.rootstock_id) ?? [];

    const pick = (id: string | null) => onChange(id === value.crop_id ? value : { crop_id: id, crop_variety_id: null, rootstock_id: null });

    const tile = (selected: boolean) =>
        `flex min-w-0 flex-col items-center gap-1 rounded-md border p-1.5 text-center text-xs leading-tight [overflow-wrap:anywhere] transition focus-within:ring-2 focus-within:ring-green-600 ${
            selected ? 'border-green-600 bg-green-50 font-medium text-green-900' : 'border-stone-200 bg-white hover:bg-stone-50'
        }`;

    return (
        <div className="space-y-3">
            <fieldset aria-describedby={errors.crop_id ? `${legendId}-error` : undefined}>
                <legend id={legendId} className="block text-sm font-medium text-stone-700">
                    {t('crop.crop')}
                </legend>
                {offered.length === 0 ? (
                    <p className="mt-1 text-sm text-stone-500">{t('crop.none_available')}</p>
                ) : (
                    <div className="mt-1 grid max-h-56 grid-cols-4 gap-1.5 overflow-y-auto p-0.5">
                        {allowNone && (
                            <label className={tile(value.crop_id === null)}>
                                <input type="radio" name={legendId} className="sr-only" checked={value.crop_id === null} onChange={() => pick(null)} />
                                <span className="flex h-8 w-8 items-center justify-center text-lg text-stone-400" aria-hidden>
                                    –
                                </span>
                                {t('crop.no_crop')}
                            </label>
                        )}
                        {offered.map((c) => (
                            <label key={c.id} className={tile(value.crop_id === c.id)}>
                                <input type="radio" name={legendId} className="sr-only" checked={value.crop_id === c.id} onChange={() => pick(c.id)} />
                                <CropIcon code={c.code} src={c.image_url} label={c.name} size={32} decorative />
                                <bdi>{c.name}</bdi>
                            </label>
                        ))}
                    </div>
                )}
                {errors.crop_id && (
                    <p id={`${legendId}-error`} className="mt-1 text-sm text-red-600" role="alert">
                        {errors.crop_id}
                    </p>
                )}
            </fieldset>
            {crop && (
                <div className="grid grid-cols-2 gap-3">
                    <SelectField
                        label={t('crop.variety')}
                        value={value.crop_variety_id ?? ''}
                        onChange={(e) => onChange({ ...value, crop_variety_id: e.target.value || null })}
                        error={errors.crop_variety_id}
                        disabled={varieties.length === 0}
                    >
                        <option value="">{varieties.length ? t('crop.any_variety') : t('crop.no_varieties')}</option>
                        {varieties.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.name}
                            </option>
                        ))}
                    </SelectField>
                    {!hideRootstock && rootstocks.length > 0 && (
                        <SelectField label={t('crop.rootstock')} value={value.rootstock_id ?? ''} onChange={(e) => onChange({ ...value, rootstock_id: e.target.value || null })} error={errors.rootstock_id}>
                            <option value="">{t('crop.no_rootstock')}</option>
                            {rootstocks.map((r) => (
                                <option key={r.id} value={r.id}>
                                    {r.name}
                                </option>
                            ))}
                        </SelectField>
                    )}
                </div>
            )}
        </div>
    );
}

/** One-line crop and variety choice for toolbars (adding plants, changing a selection). */
export function CompactCropPicker({ crops, value, onChange, noneLabel }: { crops: CropOption[]; value: CropSelection; onChange: (value: CropSelection) => void; noneLabel: string }) {
    const { t } = useTranslation();
    const crop = crops.find((c) => c.id === value.crop_id) ?? null;
    const varieties = crop?.varieties.filter((v) => v.active) ?? [];
    const select = 'max-w-44 rounded-md border border-stone-300 bg-white sf-tap px-2 py-1.5 text-sm';

    return (
        <span className="inline-flex items-center gap-1.5">
            {crop && <CropIcon code={crop.code} src={crop.image_url} label={crop.name} size={24} decorative />}
            <select aria-label={t('crop.crop')} className={select} value={value.crop_id ?? ''} onChange={(e) => onChange({ crop_id: e.target.value || null, crop_variety_id: null, rootstock_id: null })}>
                <option value="">{noneLabel}</option>
                {crops
                    .filter((c) => c.active)
                    .map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
            </select>
            {varieties.length > 0 && (
                <select aria-label={t('crop.variety')} className={select} value={value.crop_variety_id ?? ''} onChange={(e) => onChange({ ...value, crop_variety_id: e.target.value || null })}>
                    <option value="">{t('crop.any_variety')}</option>
                    {varieties.map((v) => (
                        <option key={v.id} value={v.id}>
                            {v.name}
                        </option>
                    ))}
                </select>
            )}
        </span>
    );
}
