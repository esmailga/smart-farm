/**
 * MET Norway symbol codes grouped into a few kinds of sky, each with an emoji and a
 * translation key (web.weather.sky.*).
 */
export type Sky = 'clear' | 'fair' | 'partly_cloudy' | 'cloudy' | 'fog' | 'light_rain' | 'rain' | 'heavy_rain' | 'thunder' | 'snow';

const EMOJI: Record<Sky, string> = {
    clear: '☀️',
    fair: '🌤️',
    partly_cloudy: '⛅',
    cloudy: '☁️',
    fog: '🌫️',
    light_rain: '🌦️',
    rain: '🌧️',
    heavy_rain: '🌧️',
    thunder: '⛈️',
    snow: '🌨️',
};

export function sky(symbol: string | null): Sky | null {
    if (!symbol) return null;
    const s = symbol.replace(/_(day|night|polartwilight)$/, '');
    if (s.includes('thunder')) return 'thunder';
    if (s.includes('snow') || s.includes('sleet')) return 'snow';
    if (s.includes('heavyrain')) return 'heavy_rain';
    if (s.includes('lightrain')) return 'light_rain';
    if (s.includes('rain')) return 'rain';
    if (s === 'fog') return 'fog';
    if (s === 'cloudy') return 'cloudy';
    if (s === 'partlycloudy') return 'partly_cloudy';
    if (s === 'fair') return 'fair';
    if (s === 'clearsky') return 'clear';
    return null;
}

export function skyEmoji(kind: Sky | null): string {
    return kind ? EMOJI[kind] : '·';
}
