/** The extension that fits a response's content type, for a download and for the highlighting of the body. */
export function responseExtension(contentType: string | null): string {
    const type = (contentType ?? '').toLowerCase();

    if (/json/.test(type)) {
        return 'json';
    }

    if (/html/.test(type)) {
        return 'html';
    }

    if (/xml/.test(type)) {
        return 'xml';
    }

    return /csv/.test(type) ? 'csv' : 'txt';
}

/** Whether the body of this type is text that can be shown. An empty type is taken as text. */
export function isTextType(contentType: string | null): boolean {
    return contentType === null || contentType === '' || /^(text\/|application\/(json|xml|x-www-form-urlencoded|javascript|[\w.+-]*\+(json|xml)))|json|xml/i.test(contentType);
}
