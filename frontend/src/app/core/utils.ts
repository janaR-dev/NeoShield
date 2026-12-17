/** Shared display helpers used by the page components. */

type Lang = 'en' | 'ar';

/** Arabic keeps Latin digits so codes and scores stay easy to read. */
const LOCALES: Record<Lang, string> = { en: 'en-GB', ar: 'ar-EG-u-nu-latn' };

export function fmtDate(value: string | null | undefined, lang: Lang = 'en'): string {
  if (!value) {
    return '—';
  }
  const date = new Date(value.replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) {
    return value;
  }
  return date.toLocaleDateString(LOCALES[lang], { day: '2-digit', month: 'short', year: 'numeric' });
}

export function fmtDateTime(value: string | null | undefined, lang: Lang = 'en'): string {
  if (!value) {
    return '—';
  }
  const date = new Date(value.replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) {
    return value;
  }
  return date.toLocaleString(LOCALES[lang], { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export function title(value: string | null | undefined): string {
  if (!value) {
    return '—';
  }
  return value.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

export function badgeClass(status: string | null | undefined): string {
  const key = (status ?? '').toLowerCase();
  if (['verified', 'resolved', 'completed', 'closed'].includes(key)) {
    return 'badge badge--good';
  }
  if (['new', 'high', 'overdue', 'open'].includes(key)) {
    return 'badge badge--alert';
  }
  if (['assigned', 'under_review', 'investigation', 'in_progress', 'pending_review', 'medium'].includes(key)) {
    return 'badge badge--warn';
  }
  if (['dismissed', 'cancelled', 'low'].includes(key)) {
    return 'badge badge--muted';
  }
  return 'badge';
}

export function today(): string {
  return new Date().toISOString().slice(0, 10);
}

export function daysAgo(days: number): string {
  const date = new Date();
  date.setDate(date.getDate() - days);
  return date.toISOString().slice(0, 10);
}

export function pct(value: number | null | undefined): string {
  return value === null || value === undefined ? 'n/a' : `${value}%`;
}
