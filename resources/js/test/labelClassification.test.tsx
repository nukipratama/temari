import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { ActivityDetail } from '@/types/inertia';

import HardMinuteWallet from '@/components/plan/HardMinuteWallet';
import PlanHeading from '@/components/plan/PlanHeading';
import VitalsCard from '@/components/run/VitalsCard';
import { Stat } from '@/components/ui/StatTile';

const TITLE = /\btext-eyebrow-(micro|small|hero)\b/;
const CAPTION = /\btext-label-(micro|small|hero)\b/;

const detail: ActivityDetail = {
    id: 11,
    activity_id: 99,
    name: 'Morning Run',
    start_date_local: '2026-05-10T07:00:00',
    distance: 10000,
    elapsed_time: 3600,
    average_heartrate: 152.4,
    max_heartrate: 171,
    average_cadence: 88,
    trimp_edwards: 70,
};

function expectTitle(text: string) {
    const className = screen.getByText(text).className;
    expect(className).toMatch(TITLE);
    expect(className).not.toMatch(CAPTION);
}

function expectCaption(text: string) {
    const className = screen.getByText(text).className;
    expect(className).toMatch(CAPTION);
    expect(className).not.toMatch(TITLE);
}

describe('label classification', () => {
    it('sets a page eyebrow in sans, through the Eyebrow component', () => {
        render(<PlanHeading action={null} />);

        expectTitle('Plan');
    });

    it('sets a block title that used a raw utility in sans', () => {
        render(
            <HardMinuteWallet
                budget={{
                    cap_minutes: 60,
                    spent_minutes: 29,
                    booked_minutes: 15,
                    left_minutes: 16,
                }}
            />,
        );

        expectTitle('Hard min this week');
    });

    it('splits one card by meaning, a title above its figures and captions beside them', () => {
        render(<VitalsCard detail={detail} summary={{}} />);

        expectTitle('Vitals');
        expectCaption('Heart rate');
        expectCaption('avg bpm');
    });

    it('keeps the caption beside a raw-utility figure mono', () => {
        render(<Stat label="km this week" value="12.0" />);

        expectCaption('km this week');
    });
});
