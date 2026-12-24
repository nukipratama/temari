import EffortHero from '@/components/temari/EffortHero';
import PillButton from '@/components/ui/PillButton';
import { type CatalogueEntry } from '@/lib/catalogue';

export default {
    name: 'EffortHero',
    description:
        "The block a page opens with: the day's effort color, Temari as the gauge, one big figure and one line from Temari. Race day is the only lime one; rest and empty days are dark.",
    usage: `<EffortHero
    tone={sessionTypeEffort(today.session_type)}
    day={ranKm / plannedKm}
    week={weekKm / weekPlannedKm}
    figure="3.6"
    unit="km"
    facts={['easy day', 'of 4.3 km', '6:59/km']}
    voice={line}
/>`,
    states: [
        {
            name: 'easy, done',
            render: () => (
                <EffortHero
                    tone="easy"
                    day={0.84}
                    week={0.38}
                    pose="blazing"
                    figure="3.6"
                    unit="km"
                    facts={['easy day', 'of 4.3 km', '6:59/km']}
                    voice="done, and it stayed easy. rest up for tomorrow."
                />
            ),
        },
        {
            name: 'steady, to run',
            render: () => (
                <EffortHero
                    tone="steady"
                    day={0}
                    week={0.38}
                    figure="7.0"
                    unit="km"
                    facts={['tempo day', 'to run', '4 km at 5:49']}
                    voice="settle in first. the pace comes to you."
                />
            ),
        },
        {
            name: 'hard, to run',
            render: () => (
                <EffortHero
                    tone="hard"
                    day={0}
                    week={0.27}
                    figure="8.0"
                    unit="km"
                    facts={['interval day', 'to run', '5 × 1 km at 5:17']}
                    voice="the one that counts this week. start slower than you want to."
                />
            ),
        },
        {
            name: 'rest day',
            render: () => (
                <EffortHero
                    tone="rest"
                    day={null}
                    week={0.58}
                    pose="sleepy"
                    figure="rest"
                    facts={['20.9 of 35.9 km', 'this week']}
                    voice="nothing to run today. that is the session."
                />
            ),
        },
        {
            name: 'race day',
            render: () => (
                <EffortHero
                    tone="race"
                    day={0}
                    week={0.32}
                    pose="blazing"
                    figure="56:15"
                    facts={['City 10K', 'race day', '5:38/km']}
                    voice="you did the weeks. now run the first k like it's boring."
                />
            ),
        },
        {
            name: "yesterday's session missed",
            render: () => (
                <EffortHero
                    tone="easy"
                    day={0}
                    week={0.4}
                    figure="4.0"
                    unit="km"
                    facts={['easy day', 'to run', '6:59/km']}
                    voice="yesterday's tempo is still open. today stays easy either way."
                    row={{
                        label: 'missed: tempo, 7.0 km',
                        action: 'move it',
                        href: '#',
                    }}
                />
            ),
        },
        {
            name: 'without the ring',
            render: () => (
                <EffortHero
                    tone="easy"
                    gauge={false}
                    heading={
                        <p className="type-body font-bold">
                            Sat, dec 26 · next up
                        </p>
                    }
                    figure="5.0"
                    unit="km"
                    facts={['easy day', 'to run', '6:59/km']}
                    voice="slow enough to talk."
                />
            ),
        },
        {
            name: 'no plan',
            render: () => (
                <EffortHero
                    tone="rest"
                    day={null}
                    week={null}
                    figure="13.8"
                    unit="km"
                    facts={['this week', '3 runs', 'no plan yet']}
                    voice="set one up and i'll lay out the weeks ahead."
                    action={
                        <PillButton tone="horizon">set up a plan</PillButton>
                    }
                />
            ),
        },
        {
            name: 'no runs',
            render: () => (
                <EffortHero
                    tone="rest"
                    day={null}
                    week={null}
                    pose="sleepy"
                    voice="no runs yet. the first one gives me something to compare."
                    action={<PillButton tone="horizon">sync now</PillButton>}
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
