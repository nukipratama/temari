import { Link } from '@inertiajs/react';

import UserAvatar from '@/components/UserAvatar';

interface UserAvatarLinkProps {
    name: string;
    avatarUrl: string | null;
}

/**
 * Avatar that links straight to Profile, the Me destination's only entry point.
 * The negative margin puts the avatar's edge, not its tap area's, on the column.
 */
export default function UserAvatarLink({
    name,
    avatarUrl,
}: Readonly<UserAvatarLinkProps>) {
    return (
        <Link
            href="/profile"
            aria-label={`${name}'s profile`}
            className="pressable focus-ring-top-bar -mr-1.5 -ml-1 flex size-11 items-center justify-center rounded-full"
        >
            <UserAvatar
                name={name}
                avatarUrl={avatarUrl}
                size="sm"
                className="bg-(--bar-avatar) text-(--bar-avatar-ink)"
            />
        </Link>
    );
}
