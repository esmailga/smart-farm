/** Names of the map's own buttons in the interface language: shown as tooltips and read out by screen readers. */
export function mapLocale(t: (key: string) => string): Record<string, string> {
    return {
        'NavigationControl.ZoomIn': t('map.controls.zoom_in'),
        'NavigationControl.ZoomOut': t('map.controls.zoom_out'),
        'NavigationControl.ResetBearing': t('map.controls.north'),
        'GeolocateControl.FindMyLocation': t('map.controls.my_location'),
        'GeolocateControl.LocationNotAvailable': t('map.controls.no_location'),
        'AttributionControl.ToggleAttribution': t('map.controls.credits'),
        'Map.Title': t('farm_nav.map'),
    };
}
