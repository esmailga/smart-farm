import { formatDate, formatNumber } from '../../lib/format';
import { cropArtworkUrl } from '../../lib/crops';
import type { CropOption, PlantFeatureProperties, StatusOption } from '../../types/farm';

type Translate = (key: string, replacements?: Record<string, string | number>) => string;

interface Context {
    t: Translate;
    locale: string;
    statuses: StatusOption[];
    crops: Record<string, CropOption>;
    unitName: (id: string | null) => string | null;
}

/**
 * The small box shown when hovering a plant on the map. Built with DOM nodes and
 * textContent only, so names and notes from the database are never read as HTML.
 */
export function plantSummary(plant: PlantFeatureProperties, { t, locale, statuses, crops, unitName }: Context): HTMLElement {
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

    const crop = plant.crop ? crops[plant.crop] : undefined;
    if (crop) {
        const line = document.createElement('div');
        line.className = 'plant-summary-crop';
        const icon = document.createElement('img');
        icon.src = crop.image_url || cropArtworkUrl(crop.code);
        icon.onerror = () => {
            icon.onerror = null;
            icon.src = cropArtworkUrl(null);
        };
        icon.alt = '';
        icon.width = 28;
        icon.height = 28;
        const name = document.createElement('bdi');
        const variety = plant.variety ? crop.varieties.find((v) => v.id === plant.variety)?.name : undefined;
        name.textContent = variety ? `${crop.name} · ${variety}` : crop.name;
        line.append(icon, name);
        box.append(line);
    }

    // Map tiles drop null properties, so missing values arrive as undefined: test with != null.
    const rows: [string, string | null][] = [
        [
            t('stems.section'),
            plant.stems != null
                ? t(plant.bunches ? 'stems.summary_bunches_short' : 'stems.summary_short', {
                      standing: formatNumber(plant.stems, locale),
                      bunches: formatNumber(plant.bunches ?? 0, locale),
                  })
                : null,
        ],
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
