import DownloadNotice from '@/components/ui/DownloadNotice';
import { type CatalogueEntry } from '@/lib/catalogue';

const noop = () => undefined;

export default {
    name: 'DownloadNotice',
    description:
        "Stands in for a map, chart or control whose code could not download, in the space it would have taken. The button tries again, or reloads when a deploy replaced the files or a retry can't work.",
    usage: `<RouteMap polyline={line} missing={(state) => <DownloadNotice what="the map" {...state} className="h-[17.5rem]" />} />`,
    states: [
        {
            name: 'weak connection',
            render: () => (
                <DownloadNotice
                    what="the map"
                    failure="retry"
                    onRetry={noop}
                    className="h-44"
                />
            ),
        },
        {
            name: 'after a deploy',
            render: () => (
                <DownloadNotice
                    what="the map"
                    failure="updated"
                    onRetry={noop}
                    className="h-44"
                />
            ),
        },
        {
            name: 'inline',
            render: () => (
                <DownloadNotice
                    what="the distances"
                    failure="retry"
                    onRetry={noop}
                    inline
                />
            ),
        },
    ],
} satisfies CatalogueEntry;
