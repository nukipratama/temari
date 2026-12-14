const normalise = (text: string | null): string =>
    (text ?? '').replace(/\s+/g, ' ').trim();

export function labelText(expected: string | RegExp) {
    const matches = (element: Element): boolean => {
        const text = normalise(element.textContent);

        return typeof expected === 'string'
            ? text === expected
            : expected.test(text);
    };

    return (_content: string, element: Element | null): boolean =>
        element !== null &&
        matches(element) &&
        !Array.from(element.children).some(matches);
}
