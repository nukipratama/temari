import { Navigation, Wind } from 'lucide-react';

import type { ActivityDetail } from '@/types/inertia';

import SameRouteLine, { type SameRoute } from '@/components/run/SameRouteLine';
import DownloadNotice from '@/components/ui/DownloadNotice';
import FoldCard from '@/components/ui/FoldCard';
import { Icon } from '@/components/ui/Icon';
import { lazyIsland } from '@/lib/lazyIsland';
import { formatKm } from '@/lib/pace';

const RouteMap = lazyIsland(() => import('@/components/run/RouteMap'));
const WeatherRail = lazyIsland(() => import('@/components/run/WeatherRail'));

/** The route map with the run's conditions read underneath it, behind a tap so the map only loads when asked for. */
export default function MapWeatherPanel({
    detail,
    sameRoute = null,
}: Readonly<{
    detail: ActivityDetail;
    sameRoute?: SameRoute | null;
}>) {
    const temp = detail.weather_temp_c;
    const humidity = detail.weather_humidity_pct;
    const location = detail.location_name;
    const windSpeed = detail.weather_wind_speed_kmh;
    const gust = detail.weather_wind_gust_kmh;
    const direction = detail.weather_wind_direction_deg;
    const showGust = gust != null && windSpeed != null && gust - windSpeed >= 8;
    const hasPolyline =
        detail.summary_polyline != null && detail.summary_polyline.length > 0;
    const hasConditions = temp != null || location != null;
    const feels = detail.weather_apparent_temp_c ?? null;
    const dew = detail.weather_dew_point_c ?? null;

    if (!hasPolyline && !hasConditions) {
        return null;
    }

    const facts = [
        temp != null && `${Math.round(temp)}°C`,
        location != null && splitLocationLines(location)[0],
    ].filter((fact): fact is string => fact !== false);

    return (
        <FoldCard
            title={panelTitle(hasPolyline, temp != null)}
            detail={facts.join(' · ')}
        >
            <div
                className="overflow-hidden rounded-md bg-muted"
                data-map-weather
            >
                {hasPolyline && (
                    <RouteMap
                        missing={(state) => (
                            <DownloadNotice
                                what="the map"
                                {...state}
                                className="h-[17.5rem]"
                            />
                        )}
                        fallback={
                            <div className="skeleton h-[17.5rem]" aria-hidden />
                        }
                        polyline={detail.summary_polyline ?? ''}
                        distanceKm={formatKm(detail.distance)}
                    />
                )}
                {sameRoute !== null && <SameRouteLine route={sameRoute} />}
                {hasConditions && (
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                        {temp != null && (
                            <div>
                                <b className="text-lg font-bold leading-none tabular-nums text-foreground">
                                    {Math.round(temp)}°
                                    <span className="text-xs">C</span>
                                </b>
                                {humidity != null && (
                                    <span className="mt-1 block whitespace-nowrap font-sans text-xs text-text-2">
                                        {Math.round(humidity)}% humidity
                                    </span>
                                )}
                            </div>
                        )}
                        {windSpeed != null && (
                            <div className="flex items-center gap-1 whitespace-nowrap font-sans text-xs text-text-2">
                                <Icon
                                    icon={Wind}
                                    width={12}
                                    height={12}
                                    aria-hidden
                                />
                                {Math.round(windSpeed)} km/h
                                {showGust && (
                                    <span>· gust {Math.round(gust)}</span>
                                )}
                                {direction != null && (
                                    <Icon
                                        icon={Navigation}
                                        width={10}
                                        height={10}
                                        aria-hidden
                                        style={{
                                            transform: `rotate(${direction}deg)`,
                                        }}
                                        className="text-icon-accent"
                                    />
                                )}
                            </div>
                        )}
                        {temp != null && (
                            <WeatherRail
                                fallback={
                                    (feels != null || dew != null) && (
                                        <div
                                            className="h-[3.375rem] w-full sm:order-last"
                                            aria-hidden
                                        />
                                    )
                                }
                                avg={Math.round(temp)}
                                feels={feels}
                                dew={dew}
                                peak={detail.weather_temp_max_c ?? null}
                                className="w-full sm:order-last"
                            />
                        )}
                        {location != null && (
                            <div
                                className="w-full max-w-full border-t border-border-strong pt-2 text-left sm:ml-auto sm:w-auto sm:border-t-0 sm:border-l sm:pt-0 sm:pl-3 sm:text-right"
                                title={location}
                            >
                                {(() => {
                                    const [place, region] =
                                        splitLocationLines(location);
                                    return (
                                        <>
                                            <b className="block truncate font-sans text-xs font-bold text-foreground">
                                                {place}
                                            </b>
                                            {region && (
                                                <span className="block truncate font-sans text-xs text-text-2">
                                                    {region}
                                                </span>
                                            )}
                                        </>
                                    );
                                })()}
                            </div>
                        )}
                    </div>
                )}
            </div>
        </FoldCard>
    );
}

function panelTitle(hasMap: boolean, hasWeather: boolean): string {
    if (hasMap) {
        return hasWeather ? 'map and weather' : 'map';
    }

    return hasWeather ? 'weather' : 'where';
}

/**
 * Splits a comma-separated reverse-geocoded name ("Gelora Bung Karno, Jakarta
 * Pusat, DKI Jakarta, Indonesia") into a place line and a province/country
 * line, instead of truncating the whole thing to one row. The last two
 * segments (province, country) become the second line; everything before
 * them stays on the first.
 */
function splitLocationLines(location: string): [string, string | null] {
    const parts = location.split(', ');
    if (parts.length <= 1) {
        return [location, null];
    }
    const [first = '', second = null] = parts;
    if (parts.length === 2) {
        return [first, second];
    }
    return [parts.slice(0, -2).join(', '), parts.slice(-2).join(', ')];
}
