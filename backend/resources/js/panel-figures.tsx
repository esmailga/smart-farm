import { StrictMode, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import FarmFigures, { type Chosen, type Figures, type Scope } from './Components/dashboard/FarmFigures';
import { Alert } from './Components/ui';
import { useTranslation } from './lib/i18n';
import { PanelContext, type PanelProps } from './lib/shared';
import type { FarmPageLink } from './types';

interface Loaded {
    chosen: Chosen;
    links: FarmPageLink[];
    data: Figures;
}

/** The Livewire widget around the figures (App\Filament\Org\Widgets\FarmFigures). */
interface Widget {
    figures: (farm: string | null) => Promise<Loaded>;
}

declare global {
    interface Window {
        Livewire?: { find: (id: string) => Widget | undefined };
    }
}

/** The web app's figures on the organization panel's first page, loaded after the page itself. */
function PanelFigures({ widget, scope, chosen: first }: { widget: Widget; scope: Scope; chosen: Chosen }) {
    const { t } = useTranslation();
    const [chosen, setChosen] = useState(first);
    const [loaded, setLoaded] = useState<Loaded | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        let current = true;
        setFailed(false);
        widget
            .figures(chosen.farm)
            .then((answer) => current && setLoaded(answer))
            .catch(() => current && setFailed(true));
        return () => {
            current = false;
        };
    }, [widget, chosen]);

    if (failed) return <Alert>{t('dashboard.figures.failed')}</Alert>;

    return (
        <FarmFigures
            scopes={[scope]}
            chosen={chosen}
            data={loaded?.data ?? null}
            links={loaded?.links ?? []}
            busy={loaded !== null && loaded.chosen.farm !== chosen.farm}
            onChoose={(kind, id) => setChosen({ ...chosen, farm: kind === 'farm' ? id : null })}
        />
    );
}

function start(box: HTMLElement): void {
    const id = box.closest('[wire\\:id]')?.getAttribute('wire:id');
    const widget = id ? window.Livewire?.find(id) : undefined;
    if (!widget) return;
    const { shared, scope, chosen } = JSON.parse(box.dataset.farmFigures ?? '') as { shared: PanelProps; scope: Scope; chosen: Chosen };
    createRoot(box).render(
        <StrictMode>
            <PanelContext value={shared}>
                <PanelFigures widget={widget} scope={scope} chosen={chosen} />
            </PanelContext>
        </StrictMode>,
    );
}

document.addEventListener('livewire:initialized', () => document.querySelectorAll<HTMLElement>('[data-farm-figures]').forEach(start), { once: true });
