import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { setMockPage } from '@/test/setup';

import EmptyPanel from './EmptyPanel';

beforeEach(() => {
    setMockPage({
        auth: {
            user: { id: 1, name: 'Ada', first_name: 'Ada', avatar_url: null },
        },
        flash: {},
        demoLoginEnabled: false,
    });
});

describe('EmptyPanel', () => {
    it('renders the title inside a dashed card', () => {
        const { container } = render(
            <EmptyPanel title="No data yet" className="" />,
        );
        expect(screen.getByText('No data yet')).toBeInTheDocument();
        expect(container.firstElementChild).toHaveClass(
            'border-dashed',
            'border-border-strong',
        );
    });

    it('lets a caller override the panel padding via className', () => {
        const { container } = render(
            <EmptyPanel title="x" className="py-10" />,
        );
        expect(container.firstElementChild).toHaveClass('py-10');
    });

    it('omits the body paragraph when none is given', () => {
        render(<EmptyPanel title="Title only" className="" />);
        expect(screen.getByText('Title only')).toBeInTheDocument();
    });

    it('renders the body copy when given', () => {
        render(
            <EmptyPanel
                title="Title"
                body="Sub-copy goes here."
                className=""
            />,
        );
        expect(screen.getByText('Sub-copy goes here.')).toBeInTheDocument();
    });

    it('renders the composed action node', () => {
        render(
            <EmptyPanel
                title="Title"
                action={<button type="button">Aksi</button>}
                className=""
            />,
        );
        expect(
            screen.getByRole('button', { name: 'Aksi' }),
        ).toBeInTheDocument();
    });

    it('renders the title and body in the canonical typography for every site', () => {
        render(<EmptyPanel title="Title" body="Sub-copy" className="" />);
        expect(screen.getByText('Title')).toHaveClass(
            'text-2xl',
            'text-text-2',
        );
        expect(screen.getByText('Sub-copy')).toHaveClass(
            'text-sm',
            'text-text-2',
        );
    });

    it('renders as a div by default', () => {
        const { container } = render(<EmptyPanel title="Title" />);
        expect(container.firstElementChild?.tagName).toBe('DIV');
    });

    it('renders as the given landmark element when as is set', () => {
        const { container } = render(<EmptyPanel title="Title" as="section" />);
        expect(container.firstElementChild?.tagName).toBe('SECTION');
    });
});
