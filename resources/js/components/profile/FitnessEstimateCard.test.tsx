import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import FitnessEstimateCard from './FitnessEstimateCard';

describe('FitnessEstimateCard', () => {
    it('shows VDOT and the threshold pace', () => {
        render(<FitnessEstimateCard vdot={36.94} thresholdPaceSec={325} />);

        expect(
            screen.getAllByRole('listitem').map((tile) => tile.textContent),
        ).toEqual(['VDOT36.9', 'threshold5:25 /km']);
    });

    it('shows the one that is known', () => {
        render(<FitnessEstimateCard vdot={null} thresholdPaceSec={325} />);

        expect(screen.getAllByRole('listitem')).toHaveLength(1);
        expect(screen.queryByText('VDOT')).not.toBeInTheDocument();
    });

    it('draws nothing when neither is', () => {
        const { container } = render(
            <FitnessEstimateCard vdot={null} thresholdPaceSec={null} />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
