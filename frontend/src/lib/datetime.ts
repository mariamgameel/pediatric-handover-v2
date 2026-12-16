import { getCurrentLocale, type Locale } from '@/i18n/I18nContext';
import { env } from './env';

function intlLocaleFor(locale: Locale): string {
  // Use Western (Latin) digits in Arabic clinical displays for unmistakable vitals & timestamps
  return locale === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB';
}

export function formatHospitalDateTime(
  isoUtcString: string | null | undefined,
  locale: Locale = getCurrentLocale(),
): string {
  if (!isoUtcString) {
    return '—';
  }

  const date = new Date(isoUtcString);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return new Intl.DateTimeFormat(intlLocaleFor(locale), {
    timeZone: env.hospitalTimezone,
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).format(date);
}

export function formatHospitalDate(
  isoOrDateString: string | null | undefined,
  locale: Locale = getCurrentLocale(),
): string {
  if (!isoOrDateString) {
    return '—';
  }

  const date = /^\d{4}-\d{2}-\d{2}$/.test(isoOrDateString)
    ? new Date(`${isoOrDateString}T12:00:00Z`)
    : new Date(isoOrDateString);

  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return new Intl.DateTimeFormat(intlLocaleFor(locale), {
    timeZone: env.hospitalTimezone,
    year: 'numeric',
    month: 'short',
    day: '2-digit',
  }).format(date);
}

export function localDateTimeInputToIso(value: string): string | null {
  if (!value) {
    return null;
  }

  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) {
    return null;
  }

  return parsed.toISOString();
}

export function getHospitalTodayIsoDate(referenceDate: Date = new Date()): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: env.hospitalTimezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(referenceDate);

  const year = parts.find((p) => p.type === 'year')?.value ?? '1970';
  const month = parts.find((p) => p.type === 'month')?.value ?? '01';
  const day = parts.find((p) => p.type === 'day')?.value ?? '01';
  return `${year}-${month}-${day}`;
}

export function formatPediatricAge(
  dobIsoDate: string,
  referenceDate: Date = new Date(),
  locale: Locale = getCurrentLocale(),
): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dobIsoDate);
  if (!match) {
    return '—';
  }

  const birthYear = Number(match[1]);
  const birthMonth = Number(match[2]);
  const birthDay = Number(match[3]);

  const todayIso = getHospitalTodayIsoDate(referenceDate);
  const [todayYearStr, todayMonthStr, todayDayStr] = todayIso.split('-');
  const todayYear = Number(todayYearStr);
  const todayMonth = Number(todayMonthStr);
  const todayDay = Number(todayDayStr);

  const birthUtc = Date.UTC(birthYear, birthMonth - 1, birthDay);
  const todayUtc = Date.UTC(todayYear, todayMonth - 1, todayDay);
  const totalDays = Math.max(0, Math.floor((todayUtc - birthUtc) / (1000 * 60 * 60 * 24)));

  if (locale === 'ar') {
    if (totalDays < 28) {
      if (totalDays === 1) return 'يوم واحد';
      if (totalDays === 2) return 'يومان';
      return `${totalDays} ${totalDays <= 10 ? 'أيام' : 'يوماً'}`;
    }

    if (totalDays < 84) {
      const weeks = Math.floor(totalDays / 7);
      const remDays = totalDays % 7;
      const weekText = weeks === 1 ? 'أسبوع' : weeks === 2 ? 'أسبوعان' : `${weeks} أسابيع`;
      if (remDays === 0) return weekText;
      const dayText = remDays === 1 ? 'يوم' : remDays === 2 ? 'يومان' : `${remDays} أيام`;
      return `${weekText} و${dayText}`;
    }

    let years = todayYear - birthYear;
    let months = todayMonth - birthMonth;
    if (todayDay < birthDay) months -= 1;
    if (months < 0) {
      years -= 1;
      months += 12;
    }

    if (years < 1) {
      const totalMonths = Math.max(1, months);
      if (totalMonths === 1) return 'شهر واحد';
      if (totalMonths === 2) return 'شهران';
      return `${totalMonths} ${totalMonths <= 10 ? 'أشهر' : 'شهراً'}`;
    }

    const yearText = years === 1 ? 'سنة' : years === 2 ? 'سنتان' : `${years} ${years <= 10 ? 'سنوات' : 'سنة'}`;
    if (months === 0) return yearText;
    const monthText = months === 1 ? 'شهر' : months === 2 ? 'شهران' : `${months} ${months <= 10 ? 'أشهر' : 'شهراً'}`;
    return `${yearText} و${monthText}`;
  }

  if (totalDays < 28) {
    return `${totalDays} ${totalDays === 1 ? 'day' : 'days'}`;
  }

  if (totalDays < 84) {
    const weeks = Math.floor(totalDays / 7);
    const remDays = totalDays % 7;
    if (remDays === 0) {
      return `${weeks} ${weeks === 1 ? 'wk' : 'wks'}`;
    }
    return `${weeks}w ${remDays}d`;
  }

  let years = todayYear - birthYear;
  let months = todayMonth - birthMonth;
  if (todayDay < birthDay) {
    months -= 1;
  }
  if (months < 0) {
    years -= 1;
    months += 12;
  }

  if (years < 1) {
    const totalMonths = Math.max(1, months);
    return `${totalMonths} ${totalMonths === 1 ? 'mo' : 'mos'}`;
  }

  if (months === 0) {
    return `${years} ${years === 1 ? 'yr' : 'yrs'}`;
  }

  return `${years}y ${months}m`;
}

export function formatHospitalTime(
  isoUtcString: string | null | undefined,
  locale: Locale = getCurrentLocale(),
): string {
  if (!isoUtcString) {
    return '—';
  }

  const date = new Date(isoUtcString);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return new Intl.DateTimeFormat(intlLocaleFor(locale), {
    timeZone: env.hospitalTimezone,
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).format(date);
}

/**
 * Extract `YYYY-MM-DD` and `HH:MM` parts of a UTC ISO instant in the hospital timezone.
 */
export function getHospitalDateTimeParts(isoUtcString: string): {
  date: string;
  time: string;
  localInput: string;
} {
  const d = new Date(isoUtcString);
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: env.hospitalTimezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).formatToParts(d);

  const year = parts.find((p) => p.type === 'year')?.value ?? '1970';
  const month = parts.find((p) => p.type === 'month')?.value ?? '01';
  const day = parts.find((p) => p.type === 'day')?.value ?? '01';
  const rawHour = parts.find((p) => p.type === 'hour')?.value ?? '00';
  const hour = rawHour === '24' ? '00' : rawHour;
  const minute = parts.find((p) => p.type === 'minute')?.value ?? '00';

  const date = `${year}-${month}-${day}`;
  const time = `${hour}:${minute}`;

  return {
    date,
    time,
    localInput: `${date}T${time}`,
  };
}

export function addCalendarDays(isoDate: string, deltaDays: number): string {
  const [y, m, d] = isoDate.split('-').map(Number);
  const utc = new Date(Date.UTC(y ?? 1970, (m ?? 1) - 1, (d ?? 1) + deltaDays));
  return utc.toISOString().slice(0, 10);
}

export function getCalendarDayOfWeek(isoDate: string): number {
  const [y, m, d] = isoDate.split('-').map(Number);
  return new Date(Date.UTC(y ?? 1970, (m ?? 1) - 1, d ?? 1)).getUTCDay();
}

/**
 * Return the Monday–Sunday 7-day array (`YYYY-MM-DD[]`) containing `anchorIsoDate`.
 */
export function getWeekDates(anchorIsoDate: string): string[] {
  const dow = getCalendarDayOfWeek(anchorIsoDate); // 0=Sun..6=Sat
  const offsetToMonday = dow === 0 ? -6 : 1 - dow;
  const monday = addCalendarDays(anchorIsoDate, offsetToMonday);
  return Array.from({ length: 7 }, (_, i) => addCalendarDays(monday, i));
}

/**
 * Return all calendar dates (`YYYY-MM-DD[]`) for a full Monday–Sunday month grid
 * (35 or 42 cells) covering the month of `anchorIsoDate`.
 */
export function getMonthGridDates(anchorIsoDate: string): {
  year: number;
  month: number;
  dates: string[];
} {
  const [yStr, mStr] = anchorIsoDate.split('-');
  const year = Number(yStr ?? 2026);
  const month = Number(mStr ?? 1);
  const firstOfMonth = `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-01`;
  const lastDayNum = new Date(Date.UTC(year, month, 0)).getUTCDate();
  const lastOfMonth = `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(lastDayNum).padStart(2, '0')}`;

  const firstDow = getCalendarDayOfWeek(firstOfMonth);
  const leading = firstDow === 0 ? 6 : firstDow - 1;
  const gridStart = addCalendarDays(firstOfMonth, -leading);

  const lastDow = getCalendarDayOfWeek(lastOfMonth);
  const trailing = lastDow === 0 ? 0 : 7 - lastDow;
  const totalCells = leading + lastDayNum + trailing;

  const dates = Array.from({ length: totalCells }, (_, i) =>
    addCalendarDays(gridStart, i),
  );

  return { year, month, dates };
}

export function shiftMonthIsoDate(anchorIsoDate: string, deltaMonths: number): string {
  const [yStr, mStr] = anchorIsoDate.split('-');
  const year = Number(yStr ?? 2026);
  const month = Number(mStr ?? 1);
  const shifted = new Date(Date.UTC(year, month - 1 + deltaMonths, 1));
  return shifted.toISOString().slice(0, 10);
}

export function formatHospitalMonthYear(
  isoDate: string,
  locale: Locale = getCurrentLocale(),
): string {
  const d = new Date(`${isoDate.slice(0, 7)}-15T12:00:00Z`);
  return new Intl.DateTimeFormat(intlLocaleFor(locale), {
    timeZone: 'UTC',
    year: 'numeric',
    month: 'long',
  }).format(d);
}

export function formatHospitalWeekdayShort(
  isoDate: string,
  locale: Locale = getCurrentLocale(),
): string {
  const d = new Date(`${isoDate}T12:00:00Z`);
  return new Intl.DateTimeFormat(intlLocaleFor(locale), {
    timeZone: 'UTC',
    weekday: 'short',
  }).format(d);
}

export function formatDurationCompact(
  durationMinutes: number,
  locale: Locale = getCurrentLocale(),
): string {
  const mins = Math.max(0, Math.round(durationMinutes));
  const hours = Math.floor(mins / 60);
  const rem = mins % 60;

  if (locale === 'ar') {
    if (hours === 0) return `${rem} د`;
    if (rem === 0) return `${hours} س`;
    return `${hours} س ${rem} د`;
  }

  if (hours === 0) return `${rem}m`;
  if (rem === 0) return `${hours}h`;
  return `${hours}h ${rem}m`;
}

/**
 * Determine whether a UTC interval `[startsAtIso, endsAtIso)` overlaps a hospital calendar day (`YYYY-MM-DD`).
 * Uses `Intl.DateTimeFormat` parts in `env.hospitalTimezone` so midnight boundaries respect Cairo DST.
 */
export function intervalOverlapsHospitalDay(
  startsAtIso: string,
  endsAtIso: string,
  dayIsoDate: string,
): boolean {
  const startMs = Date.parse(startsAtIso);
  const endMs = Date.parse(endsAtIso);
  if (Number.isNaN(startMs) || Number.isNaN(endMs) || endMs <= startMs) {
    return false;
  }

  const startDay = getHospitalDateTimeParts(startsAtIso).date;
  // Use 1ms before endMs so a shift ending exactly at 00:00 of the next day does not spill into the next day
  const inclusiveEndDay = getHospitalDateTimeParts(new Date(endMs - 1).toISOString()).date;

  return startDay <= dayIsoDate && inclusiveEndDay >= dayIsoDate;
}
