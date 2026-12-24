import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { makeUser, setMockPage } from '@/test/setup';

import ProfileSkeleton from './ProfileSkeleton';

describe('ProfileSkeleton', () => {
    it('names the athlete over loading shapes', () => {
        const user = makeUser();
        setMockPage({ auth: { user } });
        render(<ProfileSkeleton />);

        expect(
            screen.getByRole('heading', { level: 1, name: user.first_name }),
        ).toBeInTheDocument();
        expect(
            screen.getAllByRole('status', { name: 'Loading' }).length,
        ).toBeGreaterThan(0);
    });

    it('appears at once rather than through the page entrance', () => {
        const { container } = render(<ProfileSkeleton />);

        expect(container.querySelector('.reveal')).toBeNull();
    });
});
