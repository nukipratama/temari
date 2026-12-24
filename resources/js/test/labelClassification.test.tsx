import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { ActivityDetail } from '@/types/inertia';

import VitalsCard from '@/components/run/VitalsCard';
import StatTile from '@/components/ui/StatTile';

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

function expectCaption(text: string) {
    const className = screen.getByText(text).className;
    expect(className).toMatch(CAPTION);
    expect(className).not.toMatch(TITLE);
}

describe('label classification', () => {
    it('sets the labels beside the figures of a card as captions', () => {
        render(<VitalsCard detail={detail} summary={{}} />);

        expectCaption('Heart rate');
        expectCaption('avg bpm');
    });

    it('keeps the caption beside a raw-utility figure mono', () => {
        render(<StatTile label="km this week" value="12.0" />);

        expectCaption('km this week');
    });
});
