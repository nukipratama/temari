import BackLink from '@/components/ui/BackLink';

/** The race the hero is about, under the way back to Plan. */
export default function RaceHeading({
    name,
    line,
}: Readonly<{
    /** Left out when there is no race to name. */
    name?: string;
    line?: string;
}>) {
    return (
        <header className="mb-3">
            <BackLink
                href="/plan"
                className="hit-area focus-ring-on-sky mb-2 text-current hover:text-current"
            >
                plan
            </BackLink>
            {name === undefined ? (
                <h1 className="sr-only">your race</h1>
            ) : (
                <div className="text-center">
                    <h1 className="type-title text-balance break-words">
                        {name}
                    </h1>
                    {line && <p className="type-label">{line}</p>}
                </div>
            )}
        </header>
    );
}
