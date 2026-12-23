{{-- Drawn by resources/js/panel-figures.tsx, the same component as on the web app's first page. --}}
<x-filament-widgets::widget>
    <div wire:ignore class="sf-figures" data-farm-figures="{{ json_encode($page) }}"></div>
    @vite(['resources/css/panel-figures.css', 'resources/js/panel-figures.tsx'])
</x-filament-widgets::widget>
