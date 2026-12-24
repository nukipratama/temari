import { Download } from 'lucide-react';

import PillButton from '@/components/ui/PillButton';
import SettingsRow from '@/components/ui/SettingsRow';
import { useInstallPrompt } from '@/lib/installPrompt';

/** Offers the browser's own install prompt, and renders nothing while there is none to offer. */
export default function InstallAppSection() {
    const install = useInstallPrompt();

    if (install === null) {
        return null;
    }

    return (
        <SettingsRow
            icon={Download}
            label="put temari on your home screen"
            description="it opens full screen, like any other app."
            control={
                <PillButton
                    tone="outline"
                    className="min-h-11 flex-none"
                    onClick={() => void install()}
                >
                    install
                </PillButton>
            }
        />
    );
}
