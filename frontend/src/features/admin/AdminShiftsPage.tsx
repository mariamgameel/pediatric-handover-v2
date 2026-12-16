import { useMemo, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import {
  AlertTriangle,
  ArrowLeftRight,
  BarChart3,
  CalendarDays,
  CheckCircle2,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  Clock,
  Copy,
  Plus,
  Radio,
  RefreshCw,
  Repeat,
} from 'lucide-react';
import * as adminDoctorsApi from '@/api/adminDoctors';
import * as adminShiftsApi from '@/api/adminShifts';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type { DoctorShift, ShiftCoverageGap, ShiftType } from '@/api/types';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { useI18n } from '@/i18n/I18nContext';
import {
  addCalendarDays,
  formatDurationCompact,
  formatHospitalDate,
  formatHospitalDateTime,
  formatHospitalMonthYear,
  formatHospitalTime,
  formatHospitalWeekdayShort,
  getHospitalDateTimeParts,
  getHospitalTodayIsoDate,
  getMonthGridDates,
  getWeekDates,
  intervalOverlapsHospitalDay,
  shiftMonthIsoDate,
} from '@/lib/datetime';
import { env } from '@/lib/env';
import { CopyWeekModal } from './CopyWeekModal';
import { MonthlyHoursReportPanel } from './MonthlyHoursReportPanel';
import { RepeatShiftModal } from './RepeatShiftModal';
import { ShiftFormModal } from './ShiftFormModal';
import { SwapShiftsModal } from './SwapShiftsModal';

type CalendarViewMode = 'month' | 'week';

const SHIFT_TYPE_STYLES: Record<
  ShiftType,
  { pill: string; dot: string; cardBorder: string }
> = {
  morning: {
    pill: 'bg-sky-100 text-sky-900 border-sky-200 hover:bg-sky-200/80 dark:bg-sky-950/70 dark:text-sky-100 dark:border-sky-800',
    dot: 'bg-sky-500',
    cardBorder: 'border-s-sky-500',
  },
  evening: {
    pill: 'bg-amber-100 text-amber-900 border-amber-200 hover:bg-amber-200/80 dark:bg-amber-950/70 dark:text-amber-100 dark:border-amber-800',
    dot: 'bg-amber-500',
    cardBorder: 'border-s-amber-500',
  },
  night: {
    pill: 'bg-indigo-100 text-indigo-900 border-indigo-200 hover:bg-indigo-200/80 dark:bg-indigo-950/70 dark:text-indigo-100 dark:border-indigo-800',
    dot: 'bg-indigo-500',
    cardBorder: 'border-s-indigo-500',
  },
  custom: {
    pill: 'bg-emerald-100 text-emerald-900 border-emerald-200 hover:bg-emerald-200/80 dark:bg-emerald-950/70 dark:text-emerald-100 dark:border-emerald-800',
    dot: 'bg-emerald-500',
    cardBorder: 'border-s-emerald-500',
  },
};

function CalendarSkeleton() {
  const { t } = useI18n();
  return (
    <div
      className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-7"
      aria-busy="true"
      aria-label={t.app.loading}
    >
      {Array.from({ length: 7 }).map((_, idx) => (
        <div
          key={idx}
          className="h-32 rounded-xl border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900"
        >
          <Skeleton className="h-4 w-16" />
          <Skeleton className="mt-3 h-6 w-full" />
          <Skeleton className="mt-2 h-6 w-4/5" />
        </div>
      ))}
    </div>
  );
}

export function AdminShiftsPage() {
  const { t, formatMessage, locale } = useI18n();
  const todayIso = getHospitalTodayIsoDate();

  const [activeTab, setActiveTab] = useState<'calendar' | 'report'>('calendar');
  const [viewMode, setViewMode] = useState<CalendarViewMode>('month');
  const [anchorDate, setAnchorDate] = useState<string>(todayIso);
  const [doctorFilter, setDoctorFilter] = useState<string>('');
  const [gapsExpanded, setGapsExpanded] = useState<boolean>(false);

  const [modalOpen, setModalOpen] = useState<boolean>(false);
  const [editingShift, setEditingShift] = useState<DoctorShift | null>(null);
  const [quickAddDate, setQuickAddDate] = useState<string>(todayIso);
  const [repeatModalOpen, setRepeatModalOpen] = useState<boolean>(false);
  const [copyWeekModalOpen, setCopyWeekModalOpen] = useState<boolean>(false);
  const [swapModalOpen, setSwapModalOpen] = useState<boolean>(false);

  const cooldown = useRateLimitCooldown();

  const { visibleDates, queryFrom, queryTo, activeMonth, periodTitle } =
    useMemo(() => {
      if (viewMode === 'week') {
        const weekDates = getWeekDates(anchorDate);
        const first = weekDates[0] ?? anchorDate;
        const last = weekDates[6] ?? anchorDate;
        return {
          visibleDates: weekDates,
          queryFrom: first,
          queryTo: last,
          activeMonth: null as number | null,
          periodTitle: `${formatHospitalDate(first, locale)} – ${formatHospitalDate(last, locale)}`,
        };
      }

      const grid = getMonthGridDates(anchorDate);
      const first = grid.dates[0] ?? anchorDate;
      const last = grid.dates[grid.dates.length - 1] ?? anchorDate;
      return {
        visibleDates: grid.dates,
        queryFrom: first,
        queryTo: last,
        activeMonth: grid.month,
        periodTitle: formatHospitalMonthYear(anchorDate, locale),
      };
    }, [viewMode, anchorDate, locale]);

  const queryParams = useMemo(
    () => ({
      from: queryFrom,
      to: queryTo,
      doctor_id: doctorFilter || undefined,
    }),
    [queryFrom, queryTo, doctorFilter],
  );

  const shiftsQuery = useQuery({
    queryKey: queryKeys.adminShifts.list(queryParams),
    queryFn: async ({ signal }) => {
      try {
        return await adminShiftsApi.listShifts(queryParams, signal);
      } catch (err) {
        if (isApiClientError(err) && err.status === 429) {
          cooldown.startCooldown(err.retryAfterSeconds ?? 30);
        }
        throw err;
      }
    },
    placeholderData: keepPreviousData,
  });

  const activeDoctorsQuery = useQuery({
    queryKey: queryKeys.adminDoctors.list({ status: 'active', per_page: 100 }),
    queryFn: () =>
      adminDoctorsApi.listAdminDoctors({ status: 'active', per_page: 100 }),
    staleTime: 60_000,
  });

  const onNowQuery = useQuery({
    queryKey: queryKeys.adminShifts.onNow(),
    queryFn: ({ signal }) => adminShiftsApi.getOnNowShifts(signal),
    refetchInterval: 60_000,
  });

  const activeDoctors = activeDoctorsQuery.data?.data ?? [];
  const onNowShifts: DoctorShift[] = onNowQuery.data?.data.on_now ?? [];
  const shifts: DoctorShift[] = shiftsQuery.data?.data.shifts ?? [];
  const coverageGaps: ShiftCoverageGap[] =
    shiftsQuery.data?.data.coverage_gaps ?? [];
  const timezoneLabel =
    shiftsQuery.data?.data.range.timezone ?? env.hospitalTimezone;

  const shiftsByDay = useMemo(() => {
    const map = new Map<string, DoctorShift[]>();
    for (const day of visibleDates) {
      map.set(day, []);
    }
    for (const shift of shifts) {
      for (const day of visibleDates) {
        if (intervalOverlapsHospitalDay(shift.starts_at, shift.ends_at, day)) {
          map.get(day)?.push(shift);
        }
      }
    }
    return map;
  }, [visibleDates, shifts]);

  const gapsByDay = useMemo(() => {
    const map = new Map<string, ShiftCoverageGap[]>();
    for (const day of visibleDates) {
      map.set(day, []);
    }
    for (const gap of coverageGaps) {
      for (const day of visibleDates) {
        if (intervalOverlapsHospitalDay(gap.starts_at, gap.ends_at, day)) {
          map.get(day)?.push(gap);
        }
      }
    }
    return map;
  }, [visibleDates, coverageGaps]);

  const handlePrev = () => {
    setAnchorDate((current) =>
      viewMode === 'week'
        ? addCalendarDays(current, -7)
        : shiftMonthIsoDate(current, -1),
    );
  };

  const handleNext = () => {
    setAnchorDate((current) =>
      viewMode === 'week'
        ? addCalendarDays(current, 7)
        : shiftMonthIsoDate(current, 1),
    );
  };

  const handleToday = () => {
    setAnchorDate(getHospitalTodayIsoDate());
  };

  const openCreateModal = (dateStr?: string) => {
    setEditingShift(null);
    setQuickAddDate(dateStr ?? todayIso);
    setModalOpen(true);
  };

  const openEditModal = (shift: DoctorShift) => {
    setEditingShift(shift);
    setModalOpen(true);
  };

  const weekdayHeaders = useMemo(() => {
    const firstWeek = visibleDates.slice(0, 7);
    return firstWeek.map((d) => ({
      key: d,
      label: formatHospitalWeekdayShort(d, locale),
    }));
  }, [visibleDates, locale]);

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-2xl font-bold tracking-tight text-slate-900 dark:text-slate-100">
              {t.admin.shifts.title}
            </h1>
            <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300">
              <Clock className="h-3.5 w-3.5" aria-hidden="true" />
              <span>
                {formatMessage(t.admin.shifts.timezoneBadge, {
                  tz: timezoneLabel,
                })}
              </span>
            </span>
          </div>
          <p className="text-sm text-slate-600 dark:text-slate-400">
            {t.admin.shifts.subtitle}
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <Button
            type="button"
            variant="secondary"
            size="sm"
            onClick={() => setRepeatModalOpen(true)}
          >
            <Repeat className="h-4 w-4" aria-hidden="true" />
            <span>{t.admin.shifts.repeatButton}</span>
          </Button>
          <Button
            type="button"
            variant="secondary"
            size="sm"
            onClick={() => setCopyWeekModalOpen(true)}
          >
            <Copy className="h-4 w-4" aria-hidden="true" />
            <span>{t.admin.shifts.copyWeekButton}</span>
          </Button>
          <Button
            type="button"
            variant="secondary"
            size="sm"
            onClick={() => setSwapModalOpen(true)}
          >
            <ArrowLeftRight className="h-4 w-4" aria-hidden="true" />
            <span>{t.admin.shifts.swapButton}</span>
          </Button>
          <Button type="button" onClick={() => openCreateModal(todayIso)}>
            <Plus className="h-4 w-4" aria-hidden="true" />
            <span>{t.admin.shifts.addShift}</span>
          </Button>
        </div>
      </div>

      {/* Who is on now panel */}
      <section
        data-testid="on-now-panel"
        aria-label={t.admin.shifts.onNowTitle}
        className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900"
      >
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            <Radio
              className={[
                'h-4 w-4',
                onNowShifts.length > 0
                  ? 'text-emerald-600 dark:text-emerald-400'
                  : 'text-slate-400',
              ].join(' ')}
              aria-hidden="true"
            />
            <h2 className="text-sm font-semibold text-slate-900 dark:text-slate-100">
              {t.admin.shifts.onNowTitle}
            </h2>
            {onNowQuery.data && (
              <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                {formatMessage(t.admin.shifts.onNowCount, {
                  count: onNowShifts.length,
                })}
              </span>
            )}
          </div>

          <button
            type="button"
            onClick={() => void onNowQuery.refetch()}
            disabled={onNowQuery.isFetching}
            className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-medium text-slate-600 hover:bg-slate-50 disabled:opacity-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
          >
            <RefreshCw
              className={`h-3.5 w-3.5 ${onNowQuery.isFetching ? 'animate-spin' : ''}`}
              aria-hidden="true"
            />
            <span>{t.admin.shifts.onNowRefresh}</span>
          </button>
        </div>

        <div className="mt-3">
          {onNowQuery.isPending ? (
            <div className="flex gap-2">
              <Skeleton className="h-9 w-44" />
              <Skeleton className="h-9 w-44" />
            </div>
          ) : onNowShifts.length === 0 ? (
            <p className="text-sm text-slate-500 dark:text-slate-400">
              {t.admin.shifts.onNowEmpty}
            </p>
          ) : (
            <ul className="flex flex-wrap gap-2">
              {onNowShifts.map((shift) => {
                const docName = shift.doctor?.full_name ?? shift.doctor_id;
                const style = SHIFT_TYPE_STYLES[shift.type];
                return (
                  <li key={shift.id}>
                    <button
                      type="button"
                      data-testid={`on-now-shift-${shift.id}`}
                      onClick={() => openEditModal(shift)}
                      className={`inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors ${style.pill}`}
                    >
                      <span
                        aria-hidden="true"
                        className={`h-2 w-2 rounded-full ${style.dot}`}
                      />
                      <span className="font-semibold">{docName}</span>
                      <span className="opacity-80">
                        · {t.admin.shifts.types[shift.type]} ·{' '}
                        {formatMessage(t.admin.shifts.onNowUntil, {
                          time: formatHospitalTime(shift.ends_at, locale),
                        })}
                      </span>
                    </button>
                  </li>
                );
              })}
            </ul>
          )}
        </div>
      </section>

      {cooldown.isLocked && (
        <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
      )}

      {/* Calendar / Scheduled Hours Report tabs */}
      <div
        role="tablist"
        aria-label={t.admin.shifts.title}
        className="inline-flex rounded-xl border border-slate-200 bg-white p-1 shadow-2xs dark:border-slate-800 dark:bg-slate-900"
      >
        <button
          type="button"
          role="tab"
          aria-selected={activeTab === 'calendar'}
          onClick={() => setActiveTab('calendar')}
          className={[
            'inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition-colors',
            activeTab === 'calendar'
              ? 'bg-clinical-100 text-clinical-900 dark:bg-clinical-900/70 dark:text-clinical-100'
              : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-slate-100',
          ].join(' ')}
        >
          <CalendarDays className="h-4 w-4" aria-hidden="true" />
          <span>{t.admin.shifts.calendarTab}</span>
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={activeTab === 'report'}
          onClick={() => setActiveTab('report')}
          className={[
            'inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition-colors',
            activeTab === 'report'
              ? 'bg-clinical-100 text-clinical-900 dark:bg-clinical-900/70 dark:text-clinical-100'
              : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-slate-100',
          ].join(' ')}
        >
          <BarChart3 className="h-4 w-4" aria-hidden="true" />
          <span>{t.admin.shifts.reportTab}</span>
        </button>
      </div>

      {activeTab === 'report' ? (
        <MonthlyHoursReportPanel />
      ) : (
        <>
      {/* Toolbar */}
      <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
          {/* Navigation & period label */}
          <div className="flex flex-wrap items-center gap-2">
            <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800">
              <button
                type="button"
                aria-pressed={viewMode === 'month'}
                onClick={() => setViewMode('month')}
                className={[
                  'rounded-md px-3 py-1.5 text-xs font-semibold transition-colors',
                  viewMode === 'month'
                    ? 'bg-white text-slate-900 shadow-2xs dark:bg-slate-900 dark:text-slate-100'
                    : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-slate-100',
                ].join(' ')}
              >
                {t.admin.shifts.monthView}
              </button>
              <button
                type="button"
                aria-pressed={viewMode === 'week'}
                onClick={() => setViewMode('week')}
                className={[
                  'rounded-md px-3 py-1.5 text-xs font-semibold transition-colors',
                  viewMode === 'week'
                    ? 'bg-white text-slate-900 shadow-2xs dark:bg-slate-900 dark:text-slate-100'
                    : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-slate-100',
                ].join(' ')}
              >
                {t.admin.shifts.weekView}
              </button>
            </div>

            <div className="inline-flex items-center gap-1">
              <button
                type="button"
                onClick={handlePrev}
                aria-label={t.admin.shifts.previousPeriod}
                className="flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
              >
                <ChevronLeft className="h-4 w-4 rtl:rotate-180" aria-hidden="true" />
              </button>
              <button
                type="button"
                onClick={handleToday}
                className="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
              >
                {t.admin.shifts.today}
              </button>
              <button
                type="button"
                onClick={handleNext}
                aria-label={t.admin.shifts.nextPeriod}
                className="flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
              >
                <ChevronRight className="h-4 w-4 rtl:rotate-180" aria-hidden="true" />
              </button>
            </div>

            <h2
              data-testid="calendar-period-title"
              className="text-base font-semibold text-slate-900 dark:text-slate-100"
            >
              {periodTitle}
            </h2>
          </div>

          {/* Filter by doctor */}
          <div className="flex items-center gap-2">
            <label
              htmlFor="shift-doctor-filter"
              className="text-xs font-medium text-slate-600 dark:text-slate-400"
            >
              {t.admin.shifts.doctorFilterLabel}
            </label>
            <select
              id="shift-doctor-filter"
              value={doctorFilter}
              onChange={(e) => setDoctorFilter(e.target.value)}
              className="h-9 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 focus:border-clinical-600 focus:outline-none focus:ring-2 focus:ring-clinical-600/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
            >
              <option value="">{t.admin.shifts.allDoctors}</option>
              {activeDoctors.map((doc) => (
                <option key={doc.doctor_id} value={doc.doctor_id}>
                  {doc.full_name} ({doc.doctor_id})
                </option>
              ))}
            </select>
          </div>
        </div>

        {/* Shift type legend + Coverage summary */}
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 dark:border-slate-800">
          <div className="flex flex-wrap items-center gap-3 text-xs text-slate-600 dark:text-slate-400">
            {(['morning', 'evening', 'night', 'custom'] as const).map((type) => (
              <span key={type} className="inline-flex items-center gap-1.5">
                <span
                  aria-hidden="true"
                  className={`h-2.5 w-2.5 rounded-full ${SHIFT_TYPE_STYLES[type].dot}`}
                />
                <span>
                  {t.admin.shifts.types[type]} (
                  <bdi dir="ltr">{t.admin.shifts.presetHours[type]}</bdi>)
                </span>
              </span>
            ))}
          </div>

          {shiftsQuery.data && (
            <div>
              {coverageGaps.length === 0 ? (
                <span
                  data-testid="coverage-full-badge"
                  className="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-900 dark:bg-emerald-950/70 dark:text-emerald-200"
                >
                  <CheckCircle2 className="h-3.5 w-3.5" aria-hidden="true" />
                  <span>{t.admin.shifts.coverageFullBadge}</span>
                </span>
              ) : (
                <button
                  type="button"
                  data-testid="coverage-gaps-toggle"
                  onClick={() => setGapsExpanded((prev) => !prev)}
                  aria-expanded={gapsExpanded}
                  className="inline-flex items-center gap-1.5 rounded-full bg-rose-100 px-3 py-1 text-xs font-semibold text-rose-900 transition-colors hover:bg-rose-200 dark:bg-rose-950/70 dark:text-rose-200 dark:hover:bg-rose-900/70"
                >
                  <AlertTriangle className="h-3.5 w-3.5" aria-hidden="true" />
                  <span>
                    {formatMessage(t.admin.shifts.coverageGapsSummary, {
                      count: coverageGaps.length,
                    })}
                  </span>
                  {gapsExpanded ? (
                    <ChevronUp className="h-3.5 w-3.5" aria-hidden="true" />
                  ) : (
                    <ChevronDown className="h-3.5 w-3.5" aria-hidden="true" />
                  )}
                </button>
              )}
            </div>
          )}
        </div>

        {/* Expanded coverage gaps panel */}
        {gapsExpanded && coverageGaps.length > 0 && (
          <div
            data-testid="coverage-gaps-panel"
            className="rounded-lg border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900/60 dark:bg-rose-950/30"
          >
            <ul className="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
              {coverageGaps.map((gap, idx) => (
                <li
                  key={`${gap.starts_at}-${idx}`}
                  className="flex items-center justify-between gap-2 rounded-md bg-white px-2.5 py-1.5 text-xs text-rose-950 shadow-2xs dark:bg-slate-900 dark:text-rose-200"
                >
                  <span className="font-mono">
                    <bdi dir="ltr">
                      {formatHospitalDateTime(gap.starts_at, locale)} →{' '}
                      {formatHospitalDateTime(gap.ends_at, locale)}
                    </bdi>
                  </span>
                  <span className="shrink-0 font-semibold text-rose-700 dark:text-rose-300">
                    {formatDurationCompact(gap.duration_minutes, locale)}
                  </span>
                </li>
              ))}
            </ul>
          </div>
        )}
      </div>

      {/* Main calendar states */}
      {shiftsQuery.isPending ? (
        <CalendarSkeleton />
      ) : shiftsQuery.isError ? (
        <ErrorState
          title={t.admin.shifts.errorTitle}
          message={getErrorMessage(shiftsQuery.error)}
          onRetry={() => void shiftsQuery.refetch()}
        />
      ) : (
        <>
          {shifts.length === 0 && (
            <EmptyState
              icon={<CalendarDays className="h-7 w-7" aria-hidden="true" />}
              title={t.admin.shifts.emptyTitle}
              description={
                doctorFilter
                  ? t.admin.shifts.emptyFilteredDescription
                  : t.admin.shifts.emptyDescription
              }
              action={
                <Button type="button" onClick={() => openCreateModal(todayIso)}>
                  <Plus className="h-4 w-4" aria-hidden="true" />
                  <span>{t.admin.shifts.addShift}</span>
                </Button>
              }
            />
          )}

          {viewMode === 'month' ? (
            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-2xs dark:border-slate-800 dark:bg-slate-900">
              <div className="min-w-[680px]">
                {/* Weekday headers */}
                <div className="grid grid-cols-7 border-b border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-900/80">
                  {weekdayHeaders.map((wh) => (
                    <div
                      key={wh.key}
                      className="px-2 py-2 text-center text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                    >
                      {wh.label}
                    </div>
                  ))}
                </div>

                {/* Month grid */}
                <div className="grid grid-cols-7 divide-x divide-y divide-slate-200 rtl:divide-x-reverse dark:divide-slate-800">
                  {visibleDates.map((dayIso) => {
                    const dayMonth = Number(dayIso.slice(5, 7));
                    const dayNum = Number(dayIso.slice(8, 10));
                    const isCurrentMonth = activeMonth === dayMonth;
                    const isToday = dayIso === todayIso;
                    const dayShifts = shiftsByDay.get(dayIso) ?? [];
                    const dayGaps = gapsByDay.get(dayIso) ?? [];

                    return (
                      <div
                        key={dayIso}
                        data-testid={`calendar-day-${dayIso}`}
                        className={[
                          'min-h-[116px] p-2 transition-colors',
                          !isCurrentMonth
                            ? 'bg-slate-50/70 text-slate-400 dark:bg-slate-950/40 dark:text-slate-500'
                            : 'bg-white dark:bg-slate-900',
                          dayGaps.length > 0 && isCurrentMonth
                            ? 'ring-1 ring-inset ring-rose-200/80 dark:ring-rose-900/50'
                            : '',
                        ].join(' ')}
                      >
                        <div className="mb-1.5 flex items-center justify-between gap-1">
                          <button
                            type="button"
                            onClick={() => openCreateModal(dayIso)}
                            aria-label={formatMessage(t.admin.shifts.quickAddAria, {
                              date: dayIso,
                            })}
                            className={[
                              'inline-flex h-6 min-w-[24px] items-center justify-center rounded-full px-1.5 text-xs font-semibold transition-colors',
                              isToday
                                ? 'bg-clinical-600 text-white dark:bg-clinical-500 dark:text-slate-950'
                                : 'text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
                            ].join(' ')}
                          >
                            {dayNum}
                          </button>

                          {dayGaps.length > 0 && (
                            <span
                              data-testid={`day-gap-badge-${dayIso}`}
                              title={t.admin.shifts.coverageGapLabel}
                              className="inline-flex items-center gap-0.5 rounded bg-rose-100 px-1.5 py-0.5 text-[10px] font-semibold text-rose-800 dark:bg-rose-950 dark:text-rose-200"
                            >
                              <AlertTriangle className="h-2.5 w-2.5" aria-hidden="true" />
                              <span>{t.admin.shifts.coverageGapBadge}</span>
                            </span>
                          )}
                        </div>

                        <div className="space-y-1">
                          {dayShifts.map((shift) => {
                            const startsOnDay =
                              getHospitalDateTimeParts(shift.starts_at).date === dayIso;
                            const doctorName =
                              shift.doctor?.full_name ?? shift.doctor_id;
                            const style = SHIFT_TYPE_STYLES[shift.type];

                            return (
                              <button
                                key={`${dayIso}-${shift.id}`}
                                type="button"
                                data-testid={`shift-pill-${shift.id}`}
                                onClick={() => openEditModal(shift)}
                                aria-label={formatMessage(t.admin.shifts.editShiftAria, {
                                  type: t.admin.shifts.types[shift.type],
                                  doctor: doctorName,
                                })}
                                className={`block w-full truncate rounded border px-1.5 py-1 text-start text-[11px] font-medium transition-colors ${style.pill}`}
                              >
                                <span className="block truncate font-semibold">
                                  {!startsOnDay && (
                                    <span title={t.admin.shifts.overnightCarryLabel}>
                                      ↪{' '}
                                    </span>
                                  )}
                                  {doctorName}
                                </span>
                                <span className="block truncate font-mono text-[10px] opacity-85">
                                  <bdi dir="ltr">
                                    {formatHospitalTime(shift.starts_at, locale)}–
                                    {formatHospitalTime(shift.ends_at, locale)}
                                  </bdi>
                                </span>
                              </button>
                            );
                          })}
                        </div>
                      </div>
                    );
                  })}
                </div>
              </div>
            </div>
          ) : (
            /* Week view */
            <div
              data-testid="week-view-grid"
              className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-7"
            >
              {visibleDates.map((dayIso) => {
                const isToday = dayIso === todayIso;
                const dayShifts = shiftsByDay.get(dayIso) ?? [];
                const dayGaps = gapsByDay.get(dayIso) ?? [];

                return (
                  <section
                    key={dayIso}
                    data-testid={`week-day-${dayIso}`}
                    className={[
                      'flex flex-col rounded-xl border bg-white p-3 shadow-2xs dark:bg-slate-900',
                      isToday
                        ? 'border-clinical-500 ring-1 ring-clinical-500/40 dark:border-clinical-400'
                        : 'border-slate-200 dark:border-slate-800',
                    ].join(' ')}
                  >
                    <div className="mb-3 flex items-center justify-between border-b border-slate-100 pb-2 dark:border-slate-800">
                      <div>
                        <p className="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                          {formatHospitalWeekdayShort(dayIso, locale)}
                        </p>
                        <p className="text-sm font-bold text-slate-900 dark:text-slate-100">
                          {formatHospitalDate(dayIso, locale)}
                        </p>
                      </div>
                      <button
                        type="button"
                        onClick={() => openCreateModal(dayIso)}
                        aria-label={formatMessage(t.admin.shifts.quickAddAria, {
                          date: dayIso,
                        })}
                        className="flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                      >
                        <Plus className="h-4 w-4" aria-hidden="true" />
                      </button>
                    </div>

                    <div className="flex-1 space-y-2">
                      {dayShifts.map((shift) => {
                        const doctorName =
                          shift.doctor?.full_name ?? shift.doctor_id;
                        const style = SHIFT_TYPE_STYLES[shift.type];
                        const startsOnDay =
                          getHospitalDateTimeParts(shift.starts_at).date === dayIso;

                        return (
                          <button
                            key={`${dayIso}-${shift.id}`}
                            type="button"
                            data-testid={`week-shift-card-${shift.id}`}
                            onClick={() => openEditModal(shift)}
                            aria-label={formatMessage(t.admin.shifts.editShiftAria, {
                              type: t.admin.shifts.types[shift.type],
                              doctor: doctorName,
                            })}
                            className={`block w-full rounded-lg border border-slate-200 border-s-4 bg-slate-50/60 p-2 text-start transition-colors hover:bg-slate-100 dark:border-slate-800 dark:bg-slate-800/50 dark:hover:bg-slate-800 ${style.cardBorder}`}
                          >
                            <p className="truncate text-xs font-semibold text-slate-900 dark:text-slate-100">
                              {!startsOnDay && (
                                <span title={t.admin.shifts.overnightCarryLabel}>
                                  ↪{' '}
                                </span>
                              )}
                              {doctorName}
                            </p>
                            <p className="mt-0.5 font-mono text-[11px] text-slate-600 dark:text-slate-300">
                              <bdi dir="ltr">
                                {formatHospitalTime(shift.starts_at, locale)}–
                                {formatHospitalTime(shift.ends_at, locale)}
                              </bdi>{' '}
                              · {formatDurationCompact(shift.duration_minutes, locale)}
                            </p>
                            <p className="mt-0.5 text-[11px] font-medium text-slate-500 dark:text-slate-400">
                              {t.admin.shifts.types[shift.type]}
                              {shift.doctor?.is_deactivated
                                ? ` · ${t.admin.shifts.deactivatedDoctorTag}`
                                : ''}
                            </p>
                            {shift.notes && (
                              <p className="mt-1 line-clamp-2 text-[11px] text-slate-500 dark:text-slate-400">
                                {shift.notes}
                              </p>
                            )}
                          </button>
                        );
                      })}

                      {dayGaps.map((gap, idx) => (
                        <div
                          key={`${dayIso}-gap-${idx}`}
                          data-testid={`week-day-gap-${dayIso}`}
                          className="rounded-lg border border-dashed border-rose-300 bg-rose-50/70 p-2 text-[11px] text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                        >
                          <p className="flex items-center gap-1 font-semibold">
                            <AlertTriangle className="h-3 w-3 shrink-0" aria-hidden="true" />
                            <span>{t.admin.shifts.coverageGapLabel}</span>
                          </p>
                          <p className="mt-0.5 font-mono text-[10px]">
                            <bdi dir="ltr">
                              {formatHospitalTime(gap.starts_at, locale)}–
                              {formatHospitalTime(gap.ends_at, locale)}
                            </bdi>{' '}
                            · {formatDurationCompact(gap.duration_minutes, locale)}
                          </p>
                        </div>
                      ))}
                    </div>
                  </section>
                );
              })}
            </div>
          )}
        </>
      )}
        </>
      )}

      <ShiftFormModal
        open={modalOpen}
        onClose={() => setModalOpen(false)}
        doctors={activeDoctors}
        editingShift={editingShift}
        defaultDate={quickAddDate}
      />

      <RepeatShiftModal
        open={repeatModalOpen}
        onClose={() => setRepeatModalOpen(false)}
        doctors={activeDoctors}
        defaultStartDate={anchorDate}
      />

      <CopyWeekModal
        open={copyWeekModalOpen}
        onClose={() => setCopyWeekModalOpen(false)}
        doctors={activeDoctors}
        defaultSourceWeekStart={getWeekDates(anchorDate)[0]}
      />

      <SwapShiftsModal
        open={swapModalOpen}
        onClose={() => setSwapModalOpen(false)}
        shifts={shifts}
      />
    </div>
  );
}
