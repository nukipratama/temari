import BackLink from '@/components/ui/BackLink';

export default function RaceHeading() {
    return (
        <>
            <BackLink href="/plan" className="mb-3">
                plan
            </BackLink>
            <h1 className="font-serif text-quote-lg text-foreground italic">
                your <em className="text-horizon-ink">race.</em>
            </h1>
        </>
    );
}
