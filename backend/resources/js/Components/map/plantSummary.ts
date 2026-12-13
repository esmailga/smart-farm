import { formatDate, formatNumber } from '../../lib/format';
import type { PlantFeatureProperties, StatusOption } from '../../types/farm';

type Translate = (key: string, replacements?: Record<string, string | number>) => string;

interface Context {
    t: Translate;
    locale: string;
    statuses: StatusOption[];
    unitName: (id: string | null) => string | null;
}

/**
 * The small box shown when hovering a plant on the map. Built with DOM nodes and
 * textContent only, so names and notes from the database are never read as HTML.
 */
export function plantSummary(plant: PlantFeatureProperties, { t, locale, statuses, unitName }: Context): HTMLElement {
    const box = document.createElement('div');
    box.className = 'plant-summary';

    const head = document.createElement('div');
    head.className = 'plant-summary-head';
    const tag = document.createElement('bdi');
    tag.className = 'plant-summary-tag';
    tag.textContent = plant.tag;
    const status = document.createElement('span');
    status.className = 'plant-summary-status';
    const dot = document.createElement('span');
    dot.style.background = plant.color;
    status.append(dot, statuses.find((s) => s.value === plant.status)?.label ?? plant.status);
    head.append(tag, status);
    box.append(head);

    // Map tiles drop null properties, so missing values arrive as undefined: test with != null.
    const rows: [string, string | null][] = [
        [t('plant.land_unit'), unitName(plant.land_unit_id ?? null)],
        [t('plant.row_no'), plant.row != null ? formatNumber(plant.row, locale) : null],
        [t('plant.position_no'), plant.pos != null ? formatNumber(plant.pos, locale) : null],
        [t('plant.planted_at'), plant.planted ? formatDate(plant.planted, locale) : null],
        [t('plant.health_score'), plant.health != null ? t('plant.health_score_value', { value: formatNumber(plant.health, locale) }) : null],
    ];
    const list = document.createElement('dl');
    for (const [label, value] of rows) {
        if (value == null) continue;
        const dt = document.createElement('dt');
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.textContent = value;
        list.append(dt, dd);
    }
    if (list.childElementCount) box.append(list);

    return box;
}
