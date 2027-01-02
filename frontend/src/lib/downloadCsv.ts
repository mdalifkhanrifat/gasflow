export function downloadCsv(
    filename: string,
    rows: readonly (readonly string[])[],
): void {
    const content = rows
        .map((row) => row.map(escapeCell).join(','))
        .join('\r\n');
    downloadFile(
        filename,
        new Blob(['\uFEFF', content], { type: 'text/csv;charset=utf-8' }),
    );
}

// Plain text lines, such as recovery codes to keep.
export function downloadText(filename: string, lines: readonly string[]): void {
    downloadFile(
        filename,
        new Blob([lines.join('\r\n') + '\r\n'], {
            type: 'text/plain;charset=utf-8',
        }),
    );
}

function downloadFile(filename: string, blob: Blob): void {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function escapeCell(value: string): string {
    // A spreadsheet must not run a cell as a formula; a number below zero is none.
    const safe =
        /^[\s]*[=+@-]/.test(value) && !/^-\d+(\.\d+)?$/.test(value)
            ? "'" + value
            : value;
    return '"' + safe.replaceAll('"', '""') + '"';
}
