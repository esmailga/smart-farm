import type { IControl } from 'maplibre-gl';

/**
 * The map's expand button. The page itself makes the map larger (browsers on iPhone
 * have no full screen for pages), so this only shows the button and its state.
 */
export class ExpandControl implements IControl {
    private readonly group = document.createElement('div');
    private readonly button = document.createElement('button');

    constructor(
        private readonly labels: { expand: string; shrink: string },
        onToggle: () => void,
    ) {
        this.group.className = 'maplibregl-ctrl maplibregl-ctrl-group';
        this.button.type = 'button';
        const icon = document.createElement('span');
        icon.className = 'maplibregl-ctrl-icon';
        icon.setAttribute('aria-hidden', 'true');
        this.button.append(icon);
        this.button.addEventListener('click', onToggle);
        this.group.append(this.button);
        this.show(false);
    }

    show(expanded: boolean): void {
        const label = expanded ? this.labels.shrink : this.labels.expand;
        this.button.className = expanded ? 'maplibregl-ctrl-shrink' : 'maplibregl-ctrl-fullscreen';
        this.button.title = label;
        this.button.setAttribute('aria-label', label);
    }

    onAdd(): HTMLElement {
        return this.group;
    }

    onRemove(): void {
        this.group.remove();
    }
}
