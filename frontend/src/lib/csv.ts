/**
 * CSV helpers for files generated in the browser.
 *
 * Spreadsheet formula injection: a cell that starts with =, +, -, @, tab or
 * carriage return can be executed as a formula by Excel or LibreOffice. Such
 * cells are prefixed with a single quote so they are always shown as text.
 */
const FORMULA_START = /^[=+\-@\t\r]/;

export function escapeCsvCell(value: unknown): string {
  let text = value === null || value === undefined ? "" : String(value);

  if (FORMULA_START.test(text)) {
    text = `'${text}`;
  }

  return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

export function toCsv(rows: readonly (readonly unknown[])[]): string {
  // BOM so spreadsheet applications detect UTF-8 (Sinhala names).
  return `\uFEFF${rows.map((row) => row.map(escapeCsvCell).join(",")).join("\r\n")}\r\n`;
}

/** Triggers a download of in-memory content; nothing is stored on a server. */
export function downloadFile(content: Blob | string, filename: string): void {
  const blob =
    typeof content === "string" ? new Blob([content], { type: "text/csv;charset=utf-8" }) : content;
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");

  link.href = url;
  link.download = filename;
  link.rel = "noopener";
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}
