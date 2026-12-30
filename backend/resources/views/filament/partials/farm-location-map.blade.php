{{-- Interactive satellite map picker for CreateFarm and EditFarm (resources/js/panel-farm-map.tsx). --}}
<div wire:ignore class="sf-farm-map" data-farm-location-map="{{ json_encode($config) }}"></div>
@vite(['resources/css/panel-farm-map.css', 'resources/js/panel-farm-map.tsx'])
