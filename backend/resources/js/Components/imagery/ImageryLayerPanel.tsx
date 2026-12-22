import { Link } from '@inertiajs/react';
import { formatDate } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import Legend from './Legend';
import type { ImageryLayer, VegetationIndex } from './types';

interface Props {
    layer: ImageryLayer | null;
    loading: boolean;
    index: VegetationIndex;
    sceneId: string | null;
    pageUrl: string;
    onIndex: (index: VegetationIndex) => void;
    onScene: (id: string) => void;
    onClose: () => void;
}

/** Index choice, date slider and legend for the map's satellite imagery layer. */
export default function ImageryLayerPanel({ layer, loading, index, sceneId, pageUrl, onIndex, onScene, onClose }: Props) {
    const { t, locale, dir } = useTranslation();
    // Dates in a left-to-right row keep their own reading order.
    const date = (value: string) => (dir === 'rtl' ? `\u2067${formatDate(value, locale)}\u2069` : formatDate(value, locale));
    // Oldest on the left, so the slider runs forward in time.
    const scenes = [...(layer?.scenes ?? [])].filter((s) => s.overlays[index]).reverse();
    const position = Math.max(0, scenes.findIndex((s) => s.id === sceneId));
    const scene = scenes[position] ?? null;
    const legend = layer?.legends.find((l) => l.index === index);

    return (
        <div className="absolute start-3 top-3 z-10 w-80 max-w-[calc(100%-1.5rem)] rounded-lg border border-stone-200 bg-white text-sm shadow-md">
            <div className="flex items-center justify-between border-b border-stone-100 px-3 py-2">
                <h2 className="font-semibold">{t('imagery.layer_title')}</h2>
                <button type="button" onClick={onClose} className="-my-1 -me-2 flex h-11 w-11 items-center justify-center rounded text-lg text-stone-500 hover:bg-stone-100 md:h-8 md:w-8" aria-label={t('common.close')}>
                    ×
                </button>
            </div>
            <div className="space-y-3 px-3 py-2">
                <div role="radiogroup" aria-label={t('imagery.index')} className="flex overflow-hidden rounded-md border border-stone-300 text-xs">
                    {(['ndvi', 'ndre', 'ndwi', 'evi'] as const).map((option) => (
                        <button
                            key={option}
                            type="button"
                            role="radio"
                            aria-checked={index === option}
                            title={t(`imagery.about.${option}`)}
                            onClick={() => onIndex(option)}
                            className={`flex-1 px-2 py-1 ${index === option ? 'bg-green-700 text-white' : 'bg-white hover:bg-stone-50'}`}
                        >
                            {option.toUpperCase()}
                        </button>
                    ))}
                </div>
                <p className="text-xs text-stone-600">{t(`imagery.about.${index}`)}</p>

                {loading && !layer ? (
                    <p className="text-stone-500">{t('imagery.loading')}</p>
                ) : scenes.length === 0 ? (
                    <p className="text-stone-500">{t('imagery.no_scenes')}</p>
                ) : (
                    <div>
                        <div className="mb-1 flex items-baseline justify-between">
                            <span className="text-xs font-medium text-stone-500">{t('imagery.image_date')}</span>
                            <span className="font-medium">{scene ? formatDate(scene.date, locale) : ''}</span>
                        </div>
                        <input
                            type="range"
                            min={0}
                            max={scenes.length - 1}
                            value={position}
                            aria-label={t('imagery.image_date')}
                            onChange={(e) => onScene(scenes[Number(e.target.value)]!.id)}
                            className="w-full accent-green-700"
                            dir="ltr"
                        />
                        <div className="flex justify-between text-xs text-stone-500" dir="ltr">
                            <span>{date(scenes[0]!.date)}</span>
                            <span>{t('imagery.scene_count', { count: scenes.length })}</span>
                            <span>{date(scenes[scenes.length - 1]!.date)}</span>
                        </div>
                    </div>
                )}

                {legend && <Legend legend={legend} />}
                <Link href={`${pageUrl}?index=${index}`} className="block sf-link">
                    {t('imagery.open_page')}
                </Link>
            </div>
        </div>
    );
}
