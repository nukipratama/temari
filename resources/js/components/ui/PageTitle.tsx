import type { ReactNode } from 'react';

/** A pushed page's name, in the top bar's row beside the back chevron. */
export default function PageTitle({
    children,
}: Readonly<{ children: ReactNode }>) {
    return (
        <h1 className="page-title type-title flex min-h-11 items-center justify-center px-12 text-center text-balance">
            {children}
        </h1>
    );
}
