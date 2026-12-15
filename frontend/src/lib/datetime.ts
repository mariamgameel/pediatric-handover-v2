import { env } from './env';

export function formatHospitalDateTime(isoUtcString: string | null | undefined): string {
  if (!isoUtcString) {
    return '—';
  }

  const date = new Date(isoUtcString);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return new Intl.DateTimeFormat('en-GB', {
    timeZone: env.hospitalTimezone,
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).format(date);
}

export function formatHospitalDate(isoOrDateString: string | null | undefined): string {
  if (!isoOrDateString) {
    return '—';
  }

  const date = /^\d{4}-\d{2}-\d{2}$/.test(isoOrDateString)
    ? new Date(`${isoOrDateString}T12:00:00Z`)
    : new Date(isoOrDateString);

  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return new Intl.DateTimeFormat('en-GB', {
    timeZone: env.hospitalTimezone,
    year: 'numeric',
    month: 'short',
    day: '2-digit',
  }).format(date);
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
