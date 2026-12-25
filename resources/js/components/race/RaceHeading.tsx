/** The race the hero is about, in the top bar's row on a phone. */
export default function RaceHeading({
    name,
    line,
}: Readonly<{
    /** Left out when there is no race to name. */
    name?: string;
    line?: string;
}>) {
    if (name === undefined) {
        return <h1 className="sr-only">your race</h1>;
    }

    return (
        <header className="hero-bar-row mb-3 min-h-11 px-12 text-center">
            <h1 className="type-title text-balance break-words">{name}</h1>
            {line && <p className="type-label">{line}</p>}
        </header>
    );
}
