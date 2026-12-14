import { Children, type ReactNode } from 'react';

const DIGIT_RUN = /(\bZ\d+|\d+(?:[.:,]\d+)*)/;

function mono(part: string, key: number) {
    return (
        <span key={key} className="font-mono tabular-nums">
            {part}
        </span>
    );
}

export default function MonoDigits({
    children,
}: Readonly<{ children: ReactNode }>) {
    // eslint-disable-next-line @eslint-react/no-children-map
    return Children.map(children, (child) => {
        if (typeof child === 'number') return mono(String(child), 0);
        if (typeof child !== 'string') return child;

        return child
            .split(DIGIT_RUN)
            .map((part, index) => (index % 2 === 1 ? mono(part, index) : part));
    });
}
