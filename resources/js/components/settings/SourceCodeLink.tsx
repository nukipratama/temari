import { Code } from 'lucide-react';

import SettingsRow from '@/components/ui/SettingsRow';

export default function SourceCodeLink() {
    return (
        <SettingsRow
            icon={Code}
            label="source code"
            description="temari is open source under the AGPL"
            externalHref="https://github.com/nukipratama/temari"
            openInNewTab
        />
    );
}
