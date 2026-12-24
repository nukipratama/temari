import { render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import UserAvatarLink from './UserAvatarLink';

describe('UserAvatarLink', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('links straight to Profile', () => {
        render(<UserAvatarLink name="Ada Lovelace" avatarUrl={null} />);
        expect(
            screen.getByRole('link', { name: "Ada Lovelace's profile" }),
        ).toHaveAttribute('href', '/profile');
    });

    it('confirms a touch with the pressed state', () => {
        render(<UserAvatarLink name="Ada Lovelace" avatarUrl={null} />);
        expect(
            screen.getByRole('link', { name: "Ada Lovelace's profile" }),
        ).toHaveClass('pressable');
    });

    it('renders the initial when no avatar_url is set', () => {
        render(<UserAvatarLink name="Ada Lovelace" avatarUrl={null} />);
        expect(screen.getByText('A')).toBeInTheDocument();
    });

    it('draws a 32px avatar in a 44px tap area', () => {
        render(<UserAvatarLink name="Ada Lovelace" avatarUrl={null} />);
        const link = screen.getByRole('link', {
            name: "Ada Lovelace's profile",
        });
        expect(link).toHaveClass('size-11');
        expect(link.firstElementChild).toHaveClass('h-8', 'w-8');
    });

    it('renders the avatar image when avatar_url is provided', async () => {
        class LoadedImage {
            onload: (() => void) | null = null;
            set src(_: string) {
                queueMicrotask(() => this.onload?.());
            }
        }
        vi.stubGlobal('Image', LoadedImage);
        render(
            <UserAvatarLink
                name="Ada Lovelace"
                avatarUrl="https://example.com/a.jpg"
            />,
        );
        const link = screen.getByRole('link', {
            name: "Ada Lovelace's profile",
        });
        await waitFor(() => expect(link.querySelector('img')).not.toBeNull());
    });
});
