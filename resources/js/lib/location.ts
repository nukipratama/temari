/** The most local part of a reverse-geocoded name: "Gelora Bung Karno". */
export function placeName(location: string): string {
    return location.split(', ', 1)[0] ?? location;
}

/**
 * Splits a comma-separated reverse-geocoded name ("Gelora Bung Karno, Jakarta
 * Pusat, DKI Jakarta, Indonesia") into a place line and a province/country
 * line, instead of truncating the whole thing to one row. The last two
 * segments (province, country) become the second line; everything before
 * them stays on the first.
 */
export function splitLocationLines(location: string): [string, string | null] {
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
