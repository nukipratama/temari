import type { DownloadFailure } from '@/lib/downloadFailure';

import PillButton from '@/components/ui/PillButton';
import { cn } from '@/lib/cn';
import { reloadDocument } from '@/lib/reloadDocument';

/** Stands in for a piece of the page that could not download, in the space it would have taken. */
export default function DownloadNotice({
    what,
    failure,
    onRetry,
    inline = false,
    className,
}: Readonly<{
    /** The missing piece with its article, e.g. `the map`. */
    what: string;
    failure: DownloadFailure;
    onRetry: () => void;
    /** One line, for a control rather than a panel. */
    inline?: boolean;
    className?: string;
}>) {
    return (
        <div
            role="status"
            className={cn(
                'flex items-center text-sm text-text-2',
                inline
                    ? 'flex-wrap gap-x-3 gap-y-1.5'
                    : 'flex-col justify-center gap-2.5 rounded-lg bg-muted p-4 text-center',
                className,
            )}
        >
            <p>
                {failure === 'updated'
                    ? `temari just updated. reload to see ${what}.`
                    : `${what} didn't load.`}
            </p>
            <PillButton
                tone="outline"
                size="sm"
                className="hit-area"
                onClick={failure === 'retry' ? onRetry : reloadDocument}
            >
                {failure === 'retry' ? 'try again' : 'reload'}
            </PillButton>
        </div>
    );
}
