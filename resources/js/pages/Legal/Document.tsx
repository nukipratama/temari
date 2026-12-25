import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, ChevronDown } from 'lucide-react';
import { Fragment, type ReactNode, useEffect } from 'react';

import type { SharedProps } from '@/types/inertia';

import { Card } from '@/components/ui/card';
import { Icon } from '@/components/ui/Icon';
import PageContainer from '@/components/ui/PageContainer';
import { bareLayout } from '@/layouts/BareShell';

interface Section {
    id?: string;
    heading: string;
    paragraphs: string[];
}

interface DocumentProps {
    slug: string;
    title: string;
    updated: string;
    intro: string;
    summary: string[];
    sections: Section[];
}

const DOCUMENTS: ReadonlyArray<{ slug: string; href: string; label: string }> =
    [
        { slug: 'terms', href: '/terms', label: 'terms of use' },
        { slug: 'privacy', href: '/privacy', label: 'privacy policy' },
        {
            slug: 'training-disclaimer',
            href: '/training-disclaimer',
            label: 'training disclaimer',
        },
    ];

const URL_SPLIT = /(https?:\/\/\S+[^\s,.])/g;
const IS_URL = /^https?:\/\/\S+$/;

/** Turns bare URLs in the copy into links without pulling in a markdown parser. */
function linkify(text: string): ReactNode {
    let offset = 0;

    return text.split(URL_SPLIT).map((part) => {
        const key = `${offset}:${part}`;
        offset += part.length;

        return IS_URL.test(part) ? (
            <a
                key={key}
                href={part}
                rel="noreferrer noopener"
                target="_blank"
                className="active:opacity-70 underline decoration-horizon-deep underline-offset-2 hover:text-foreground"
            >
                {part}
            </a>
        ) : (
            <Fragment key={key}>{part}</Fragment>
        );
    });
}

/** Where the arrow goes: signed in, the screen that links to this document. */
function backTarget(slug: string, signedIn: boolean) {
    if (!signedIn) return { href: '/login', label: 'Login' };

    return slug === 'training-disclaimer'
        ? { href: '/plan', label: 'Plan' }
        : { href: '/settings', label: 'Settings' };
}

export default function LegalDocument({
    slug,
    title,
    updated,
    intro,
    summary,
    sections,
}: Readonly<DocumentProps>) {
    const { user } = usePage<SharedProps>().props.auth;
    const back = backTarget(slug, user !== null);

    useEffect(() => {
        const linked = document.getElementById(window.location.hash.slice(1));
        if (linked instanceof HTMLDetailsElement) {
            linked.open = true;
            linked.scrollIntoView();
        }
    }, []);

    return (
        <>
            <Head title={title} />
            <PageContainer className="max-w-[46rem] pt-0 pb-12">
                <header className="relative flex min-h-11 items-center justify-center px-12">
                    <Link
                        href={back.href}
                        aria-label={`Back to ${back.label}`}
                        className="pressable focus-ring absolute left-0 inline-flex size-11 items-center justify-center rounded-full hover:opacity-70"
                    >
                        <Icon
                            icon={ArrowLeft}
                            width={20}
                            height={20}
                            aria-hidden
                        />
                    </Link>
                    <h1 className="type-title text-center text-balance">
                        {title}
                    </h1>
                </header>
                <p className="type-label text-center text-text-2">
                    updated {updated}
                </p>

                <p className="type-body mt-3 max-w-[62ch] text-text-2">
                    {linkify(intro)}
                </p>

                <Card
                    render={<section aria-label="the short version" />}
                    className="mt-4"
                >
                    <h2 className="type-title">the short version</h2>
                    <ul className="type-body mt-2.5 flex flex-col gap-2">
                        {summary.map((line) => (
                            <li
                                key={line}
                                className="flex max-w-[62ch] gap-2.5 before:mt-[0.5em] before:size-2 before:flex-none before:rounded-full before:bg-horizon-deep"
                            >
                                {line}
                            </li>
                        ))}
                    </ul>
                </Card>

                <Card className="mt-4 divide-y divide-border py-1.5">
                    {sections.map((section) => (
                        <details
                            key={section.heading}
                            id={section.id}
                            className="group scroll-mt-4"
                        >
                            <summary className="pressable focus-ring flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 rounded-xs py-2 [&::-webkit-details-marker]:hidden">
                                <h2 className="type-body font-bold">
                                    {section.heading}
                                </h2>
                                <Icon
                                    icon={ChevronDown}
                                    className="size-4 flex-none text-text-2 transition-transform duration-200 group-open:rotate-180 motion-reduce:transition-none"
                                    aria-hidden
                                />
                            </summary>
                            <div className="type-body flex max-w-[62ch] flex-col gap-3 pb-4 text-text-2">
                                {section.paragraphs.map((paragraph) => (
                                    <p key={paragraph}>{linkify(paragraph)}</p>
                                ))}
                            </div>
                        </details>
                    ))}
                </Card>

                <nav aria-label="Other documents" className="mt-4">
                    <ul className="flex flex-wrap gap-2.5">
                        {DOCUMENTS.filter(
                            (document) => document.slug !== slug,
                        ).map((document) => (
                            <li key={document.slug}>
                                <Link
                                    href={document.href}
                                    className="pressable focus-ring type-label inline-flex min-h-11 items-center rounded-full bg-secondary px-4 font-bold text-foreground"
                                >
                                    {document.label}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </nav>
            </PageContainer>
        </>
    );
}

LegalDocument.layout = bareLayout;
