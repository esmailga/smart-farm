import { useTranslation } from '../../lib/i18n';
import type { IndexLegend } from './types';

/** Colour bar of an index, low to high, with the values at its ends. */
export default function Legend({ legend }: { legend: IndexLegend }) {
    const { t } = useTranslation();
    const stops = [...legend.stops].sort((a, b) => a[0] - b[0]);
    const lo = stops[0]?.[0] ?? 0;
    const hi = stops[stops.length - 1]?.[0] ?? 1;
    const gradient = stops.map(([v, c]) => `${c} ${(((v - lo) / (hi - lo || 1)) * 100).toFixed(0)}%`).join(', ');

    return (
        <div className="text-xs" dir="ltr">
            <div className="h-2.5 rounded" style={{ background: `linear-gradient(to right, ${gradient})` }} />
            <div className="mt-0.5 flex justify-between text-stone-600">
                <span>
                    {lo} · {t(`imagery.low.${legend.index}`)}
                </span>
                <span>
                    {t(`imagery.high.${legend.index}`)} · {hi}
                </span>
            </div>
        </div>
    );
}
