import { fireEvent, render, screen } from '@testing-library/react';
import { type ReactElement } from 'react';
import { describe, expect, it, vi } from 'vitest';

import type { ActivityDetail } from '@/types/inertia';

import MapWeatherPanel from './MapWeatherPanel';

// RouteMap is lazy()-loaded and wraps real leaflet/react-leaflet/@mapbox/polyline
// (see its own dedicated test file for those stubs). Stub it here too so the
// dynamic import resolving after a test's assertions doesn't try to mount the
// real map against jsdom without those stubs.
vi.mock('@/components/run/RouteMap', () => ({
    default: () => <div data-testid="route-map" />,
}));

function detail(overrides: Partial<ActivityDetail> = {}): ActivityDetail {
    return {
        id: 11,
        activity_id: 99,
        name: 'Morning Run',
        start_date_local: '2026-05-10T07:00:00',
        distance: 10000,
        elapsed_time: 3600,
        average_heartrate: 150,
        trimp_edwards: 70,
        weather_temp_c: 32,
        weather_humidity_pct: 80,
        location_name: 'Senayan, Jakarta Pusat',
        ...overrides,
    };
}

function renderOpen(panel: ReactElement) {
    const view = render(panel);
    const toggle = screen.queryByRole('button');
    if (toggle !== null) {
        fireEvent.click(toggle);
    }

    return view;
}

describe('MapWeatherPanel', () => {
    it.each([
        ['map and weather 32°C · Senayan', {}],
        ['map Senayan', { weather_temp_c: null }],
        ['weather 32°C · Senayan', { summary_polyline: null }],
        ['where Senayan', { summary_polyline: null, weather_temp_c: null }],
    ])('is one row, "%s", until tapped', (name, overrides) => {
        render(
            <MapWeatherPanel
                detail={detail({ summary_polyline: 'abc123', ...overrides })}
            />,
        );

        expect(screen.getByRole('button', { name })).toBeInTheDocument();
        expect(screen.queryByText(/humidity/)).not.toBeInTheDocument();
        expect(screen.queryByTestId('route-map')).not.toBeInTheDocument();
    });

    it('renders temp + humidity + location when present', () => {
        renderOpen(<MapWeatherPanel detail={detail()} />);
        expect(screen.getAllByText(/32°/)).toHaveLength(2);
        expect(screen.getByText(/80% humidity/)).toBeInTheDocument();
        // Splits across two lines (place / province): "Senayan" then "Jakarta Pusat".
        expect(screen.getByText('Senayan')).toBeInTheDocument();
        expect(screen.getByText('Jakarta Pusat')).toBeInTheDocument();
    });

    it('renders nothing above the map when there is neither temp nor location', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({ weather_temp_c: null, location_name: null })}
            />,
        );
        expect(screen.queryByText(/humidity/)).not.toBeInTheDocument();
        expect(screen.queryByText('Senayan')).not.toBeInTheDocument();
    });

    it('hides the humidity line when the reading is missing', () => {
        renderOpen(
            <MapWeatherPanel detail={detail({ weather_humidity_pct: null })} />,
        );
        expect(screen.getAllByText(/32°/)).toHaveLength(2);
        expect(screen.queryByText(/humidity/)).not.toBeInTheDocument();
    });

    it('keeps a single-segment location on one line', () => {
        renderOpen(
            <MapWeatherPanel detail={detail({ location_name: 'Senayan' })} />,
        );
        expect(screen.getByText('Senayan')).toBeInTheDocument();
    });

    it('splits a 4-segment location into place + province,country lines (no truncation)', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    location_name:
                        'Gelora Bung Karno, Jakarta Pusat, DKI Jakarta, Indonesia',
                })}
            />,
        );
        expect(
            screen.getByText('Gelora Bung Karno, Jakarta Pusat'),
        ).toBeInTheDocument();
        expect(screen.getByText('DKI Jakarta, Indonesia')).toBeInTheDocument();
    });

    it('hides the wind row when weather_wind_speed_kmh is absent', () => {
        renderOpen(<MapWeatherPanel detail={detail()} />);
        expect(screen.queryByText(/km\/h/)).not.toBeInTheDocument();
    });

    it('renders the wind row when weather_wind_speed_kmh is present', () => {
        renderOpen(
            <MapWeatherPanel detail={detail({ weather_wind_speed_kmh: 18 })} />,
        );
        expect(screen.getByText(/18 km\/h/)).toBeInTheDocument();
        expect(screen.queryByText(/gust/)).not.toBeInTheDocument();
    });

    it('shows the gust reading when it clears the 8 km/h delta threshold', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    weather_wind_speed_kmh: 18,
                    weather_wind_gust_kmh: 30,
                })}
            />,
        );
        expect(screen.getByText(/gust 30/)).toBeInTheDocument();
    });

    it('hides the gust reading when it is within the 8 km/h delta threshold', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    weather_wind_speed_kmh: 18,
                    weather_wind_gust_kmh: 24,
                })}
            />,
        );
        expect(screen.getByText(/18 km\/h/)).toBeInTheDocument();
        expect(screen.queryByText(/gust/)).not.toBeInTheDocument();
    });

    it('rotates the direction arrow to the recorded bearing', () => {
        const { container } = renderOpen(
            <MapWeatherPanel
                detail={detail({
                    weather_wind_speed_kmh: 18,
                    weather_wind_direction_deg: 135,
                })}
            />,
        );
        expect(
            container.querySelector('[style*="rotate(135deg)"]'),
        ).not.toBeNull();
    });

    it('hides the map area when no polyline is present', () => {
        const { container } = renderOpen(
            <MapWeatherPanel detail={detail({ summary_polyline: null })} />,
        );
        expect(container.querySelector('.skeleton')).toBeNull();
    });

    it('hides the map area when the polyline is an empty string', () => {
        const { container } = renderOpen(
            <MapWeatherPanel detail={detail({ summary_polyline: '' })} />,
        );
        expect(container.querySelector('.skeleton')).toBeNull();
    });

    it('shows the map suspense fallback when a polyline IS present', () => {
        const { container } = renderOpen(
            <MapWeatherPanel detail={detail({ summary_polyline: 'abc123' })} />,
        );
        expect(container.querySelector('.skeleton')).not.toBeNull();
        expect(container.querySelector('.h-\\[17\\.5rem\\]')).not.toBeNull();
        expect(container.querySelector('.h-\\[280px\\]')).toBeNull();
    });

    it('keeps the wind and humidity units on one line', () => {
        renderOpen(
            <MapWeatherPanel detail={detail({ weather_wind_speed_kmh: 11 })} />,
        );
        expect(screen.getByText(/80% humidity/)).toHaveClass(
            'whitespace-nowrap',
        );
        expect(screen.getByText(/11 km\/h/)).toHaveClass('whitespace-nowrap');
    });

    it('titles the place with its full name', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    location_name:
                        'Alun-alun Kidul, Yogyakarta, DIY, Indonesia',
                })}
            />,
        );
        expect(
            screen.getByTitle('Alun-alun Kidul, Yogyakarta, DIY, Indonesia'),
        ).toBeInTheDocument();
    });

    it('sets the place across from the temperature, right-aligned at every width, with the wind below', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    location_name: 'Senayan, Jakarta',
                    weather_wind_speed_kmh: 11,
                })}
            />,
        );

        const place = screen.getByTitle('Senayan, Jakarta');
        expect(place).toHaveClass('text-right', 'min-w-0', 'flex-1');
        expect(place.className).not.toMatch(/border|sm:/);

        const topRow = place.parentElement;
        expect(topRow?.firstElementChild).toContainElement(
            screen.getByText(/80% humidity/),
        );
        expect(topRow?.lastElementChild).toBe(place);
        expect(topRow).not.toContainElement(screen.getByText(/11 km\/h/));
    });

    it('wraps a long place name before it cuts it', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({ location_name: 'Senayan, Jakarta' })}
            />,
        );

        expect(screen.getByText('Senayan')).toHaveClass('line-clamp-3');
        expect(screen.getByText('Senayan')).not.toHaveClass('truncate');
    });

    it('gives the place the row alone when there is no temperature', () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    location_name: 'Senayan, Jakarta',
                    weather_temp_c: null,
                })}
            />,
        );

        const place = screen.getByTitle('Senayan, Jakarta');
        expect(place).not.toHaveClass('text-right');
        expect(place.parentElement?.children).toHaveLength(1);
    });

    it("draws the weather rail from the run's feels-like, dew point and peak", async () => {
        renderOpen(
            <MapWeatherPanel
                detail={detail({
                    weather_temp_c: 29.4,
                    weather_temp_max_c: 33,
                    weather_dew_point_c: 23,
                    weather_apparent_temp_c: 34,
                })}
            />,
        );
        expect(
            await screen.findByRole('img', {
                name: 'average 29°C, felt like 34°C, dew point 23°C, peak 33°C',
            }),
        ).toBeInTheDocument();
    });

    it('keeps the old layout on a run read before the new readings existed', () => {
        renderOpen(<MapWeatherPanel detail={detail()} />);
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.getByText(/80% humidity/)).toBeInTheDocument();
    });
});
