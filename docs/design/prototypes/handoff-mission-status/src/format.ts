/** 2026-10-24T08:39:00 → "24/10" */
export function dayMonth(iso: string): string {
  const d = new Date(iso);
  return String(d.getDate()).padStart(2, '0') + '/' + String(d.getMonth() + 1).padStart(2, '0');
}

/** 2026-10-23T21:13:00 → "21h13" (format belge) */
export function hhmm(iso: string): string {
  const d = new Date(iso);
  return String(d.getHours()).padStart(2, '0') + 'h' + String(d.getMinutes()).padStart(2, '0');
}

/** "Samy Ftaita" → "S.F." ; "Jean-Marc De Smet" → "J.D." (2 premières parties max) */
export function initials(fullName: string): string {
  return fullName
    .trim()
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0].toUpperCase() + '.')
    .join('');
}
