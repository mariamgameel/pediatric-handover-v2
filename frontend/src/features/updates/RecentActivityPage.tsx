import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { type InfiniteData, useInfiniteQuery } from '@tanstack/react-query';
import {
  Activity,
  ArrowUpRight,
  Calendar,
  Clock,
  CornerDownRight,
  Filter,
  GitBranch,
  UserX,
  X,
} from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import type {
  ApiResponseResult,
  CursorPaginationMeta,
  RecentClinicalUpdate,
} from '@/api/types';
import * as updatesApi from '@/api/updates';
import { Button } from '@/components/Button';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useAuth } from '@/features/auth/AuthContext';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { en, formatMessage } from '@/i18n/en';
import { formatHospitalDateTime } from '@/lib/datetime';
import { env } from '@/lib/env';

const PER_PAGE = 20;

type SincePreset = 'all' | '24h' | '7d' | 'custom';
type RecentPage = ApiResponseResult<RecentClinicalUpdate[], CursorPaginationMeta>;

function ActivitySkeleton() {
  return (
    <div className="space-y-3" aria-busy="true" aria-label={en.app.loading}>
      {Array.from({ length: 4 }).map((_, idx) => (
        <div
          key={idx}
          className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
          <div className="flex items-center justify-between gap-4">
            <Skeleton className="h-5 w-48" />
            <Skeleton className="h-4 w-28" />
          </div>
          <Skeleton className="h-4 w-40" />
          <Skeleton className="h-4 w-full" />
          <Skeleton className="h-4 w-4/5" />
        </div>
      ))}
    </div>
  );
}

function RecentActivityCard({ update }: { update: RecentClinicalUpdate }) {
  const isCorrection = update.corrects_update_id !== null;
  const correctionsCount = update.corrections_count ?? 0;

  return (
    <article
      className={[
        'rounded-xl border bg-white p-4 shadow-2xs sm:p-5 dark:bg-slate-900',
        isCorrection
          ? 'border-s-4 border-slate-200 border-s-purple-500 dark:border-slate-800 dark:border-s-purple-400'
          : 'border-slate-200 dark:border-slate-800',
      ].join(' ')}
    >
      {/* Patient link bar */}
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2.5 dark:border-slate-800">
        <Link
          to={`/patients/${encodeURIComponent(update.patient.patient_id)}`}
          className="group inline-flex min-h-[36px] flex-wrap items-center gap-2 rounded-md text-sm font-semibold text-clinical-800 transition-colors hover:text-clinical-600 dark:text-clinical-300 dark:hover:text-clinical-200"
        >
          <span className="group-hover:underline">{update.patient.full_name}</span>
          <span className="rounded bg-clinical-50 px-2 py-0.5 font-mono text-xs font-medium text-clinical-800 dark:bg-clinical-950/70 dark:text-clinical-200">
            {update.patient.patient_id}
          </span>
          <ArrowUpRight
            className="h-4 w-4 shrink-0 opacity-70 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5"
            aria-hidden="true"
          />
        </Link>

        <time
          dateTime={update.created_at}
          className="inline-flex shrink-0 items-center gap-1.5 text-xs font-medium text-slate-600 dark:text-slate-400"
        >
          <Clock className="h-3.5 w-3.5" aria-hidden="true" />
          <span>{formatHospitalDateTime(update.created_at)}</span>
        </time>
      </div>

      {/* Author & badges */}
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-sm font-semibold text-slate-900 dark:text-slate-100">
          {update.author.full_name}
        </span>
        <span className="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-400">
          {update.author.doctor_id}
        </span>

        {update.author.is_deactivated && (
          <span className="inline-flex items-center gap-1 rounded-full bg-slate-200 px-2 py-0.5 text-[11px] font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-300">
            <UserX className="h-3 w-3" aria-hidden="true" />
            <span>{en.updates.authorDeactivatedBadge}</span>
          </span>
        )}

        {isCorrection && (
          <span className="inline-flex items-center gap-1 rounded-full bg-purple-100 px-2 py-0.5 text-[11px] font-semibold text-purple-800 dark:bg-purple-950 dark:text-purple-200">
            <GitBranch className="h-3 w-3" aria-hidden="true" />
            <span>{en.updates.correctionBadge}</span>
          </span>
        )}

        {correctionsCount > 0 && (
          <span className="inline-flex items-center rounded-full border border-purple-200 bg-purple-50 px-2 py-0.5 text-[11px] font-semibold text-purple-900 dark:border-purple-800 dark:bg-purple-950/60 dark:text-purple-200">
            {formatMessage(en.updates.correctedBadge, { count: correctionsCount })}
          </span>
        )}
      </div>

      {update.corrects_update_id && (
        <p className="mt-2 inline-flex items-center gap-1.5 rounded-md border border-purple-200 bg-purple-50 px-2.5 py-1 text-xs font-medium text-purple-900 dark:border-purple-800 dark:bg-purple-950/60 dark:text-purple-200">
          <CornerDownRight className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
          <span>
            {en.updates.correctsPrefix}{' '}
            <span className="font-mono">{update.corrects_update_id}</span>
          </span>
        </p>
      )}

      {/* Plain-text clinical update body only */}
      <p className="mt-3 whitespace-pre-wrap break-words text-sm leading-relaxed text-slate-800 dark:text-slate-200">
        {update.content}
      </p>
    </article>
  );
}

export function RecentActivityPage() {
  const { doctor } = useAuth();
  const cooldown = useRateLimitCooldown();

  const [sincePreset, setSincePreset] = useState<SincePreset>('all');
  const [presetSinceIso, setPresetSinceIso] = useState<string>('');
  const [customSinceInput, setCustomSinceInput] = useState<string>('');
  const [onlyMine, setOnlyMine] = useState(false);

  const effectiveSinceIso = useMemo(() => {
    if (sincePreset === 'all') return undefined;
    if (sincePreset === '24h' || sincePreset === '7d') {
      return presetSinceIso || undefined;
    }
    if (!customSinceInput) return undefined;
    const parsed = new Date(customSinceInput);
    return Number.isNaN(parsed.getTime()) ? undefined : parsed.toISOString();
  }, [sincePreset, presetSinceIso, customSinceInput]);

  const filters = useMemo(
    () => ({
      per_page: PER_PAGE,
      since: effectiveSinceIso,
      doctor_id: onlyMine && doctor ? doctor.doctor_id : undefined,
    }),
    [effectiveSinceIso, onlyMine, doctor],
  );

  const recentQuery = useInfiniteQuery<
    RecentPage,
    Error,
    InfiniteData<RecentPage, string | undefined>,
    ReturnType<typeof queryKeys.updates.recent>,
    string | undefined
  >({
    queryKey: queryKeys.updates.recent(filters),
    queryFn: ({ pageParam }) =>
      updatesApi.listRecentUpdates({
        ...filters,
        cursor: pageParam,
      }),
    initialPageParam: undefined,
    getNextPageParam: (lastPage) =>
      lastPage.meta?.has_more && lastPage.meta.next_cursor
        ? lastPage.meta.next_cursor
        : undefined,
  });

  useEffect(() => {
    if (
      recentQuery.error &&
      isApiClientError(recentQuery.error) &&
      recentQuery.error.status === 429
    ) {
      cooldown.startCooldown(recentQuery.error.retryAfterSeconds);
    }
  }, [recentQuery.error, cooldown.startCooldown]);

  const updates = useMemo(() => {
    const seen = new Set<string>();
    const list: RecentClinicalUpdate[] = [];
    for (const page of recentQuery.data?.pages ?? []) {
      for (const item of page.data) {
        if (!seen.has(item.update_id)) {
          seen.add(item.update_id);
          list.push(item);
        }
      }
    }
    return list;
  }, [recentQuery.data]);

  const hasActiveFilters = sincePreset !== 'all' || onlyMine;

  const handleSincePresetChange = (next: SincePreset) => {
    setSincePreset(next);
    if (next === '24h') {
      setPresetSinceIso(new Date(Date.now() - 24 * 60 * 60 * 1000).toISOString());
    } else if (next === '7d') {
      setPresetSinceIso(
        new Date(Date.now() - 7 * 24 * 60 * 60 * 1000).toISOString(),
      );
    } else {
      setPresetSinceIso('');
    }
  };

  const clearFilters = () => {
    setSincePreset('all');
    setPresetSinceIso('');
    setCustomSinceInput('');
    setOnlyMine(false);
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div className="space-y-1">
          <h1 className="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
            {en.activity.title}
          </h1>
          <p className="text-sm text-slate-600 dark:text-slate-400">
            {en.activity.subtitle}
          </p>
        </div>

        <p className="text-xs text-slate-500 dark:text-slate-400">
          {formatMessage(en.patients.hospitalTimeNotice, {
            timezone: env.hospitalTimezone,
          })}
        </p>
      </div>

      {/* Filters */}
      <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
          <div className="flex-1 space-y-1">
            <label
              htmlFor="activity-since-preset"
              className="flex items-center gap-1.5 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              <Calendar className="h-3.5 w-3.5" aria-hidden="true" />
              <span>{en.updates.filterSinceLabel}</span>
            </label>
            <select
              id="activity-since-preset"
              value={sincePreset}
              onChange={(e) =>
                handleSincePresetChange(e.target.value as SincePreset)
              }
              className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
            >
              <option value="all">{en.updates.filterSinceAll}</option>
              <option value="24h">{en.updates.filterSince24h}</option>
              <option value="7d">{en.updates.filterSince7d}</option>
              <option value="custom">{en.updates.filterSinceCustom}</option>
            </select>
          </div>

          {sincePreset === 'custom' && (
            <div className="flex-1 space-y-1">
              <label
                htmlFor="activity-since-custom"
                className="block text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                {en.updates.filterSinceInputLabel}
              </label>
              <input
                id="activity-since-custom"
                type="datetime-local"
                value={customSinceInput}
                onChange={(e) => setCustomSinceInput(e.target.value)}
                className="min-h-[44px] w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-clinical-400"
              />
            </div>
          )}

          <div className="flex flex-wrap items-center gap-2">
            {doctor && (
              <Button
                type="button"
                variant={onlyMine ? 'primary' : 'secondary'}
                onClick={() => setOnlyMine((prev) => !prev)}
                aria-pressed={onlyMine}
                leftIcon={<Filter className="h-4 w-4" aria-hidden="true" />}
              >
                {en.updates.filterOnlyMine}
              </Button>
            )}

            {hasActiveFilters && (
              <Button
                type="button"
                variant="ghost"
                onClick={clearFilters}
                leftIcon={<X className="h-4 w-4" aria-hidden="true" />}
              >
                {en.updates.filterClear}
              </Button>
            )}
          </div>
        </div>
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />

      {recentQuery.isLoading ? (
        <ActivitySkeleton />
      ) : recentQuery.isError ? (
        <ErrorState
          title={en.activity.errorTitle}
          message={getErrorMessage(recentQuery.error)}
          onRetry={() => void recentQuery.refetch()}
          retryDisabled={cooldown.isLocked}
        />
      ) : updates.length === 0 ? (
        <EmptyState
          icon={<Activity className="h-6 w-6" aria-hidden="true" />}
          title={
            hasActiveFilters
              ? en.activity.emptyFilteredTitle
              : en.activity.emptyTitle
          }
          description={
            hasActiveFilters
              ? en.activity.emptyFilteredDescription
              : en.activity.emptyDescription
          }
          action={
            hasActiveFilters ? (
              <Button variant="secondary" onClick={clearFilters}>
                {en.updates.filterClear}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <div className="space-y-3">
          <ol className="space-y-3" aria-label={en.activity.title}>
            {updates.map((update) => (
              <li key={update.update_id}>
                <RecentActivityCard update={update} />
              </li>
            ))}
          </ol>

          <div className="flex justify-center pt-2">
            {recentQuery.hasNextPage ? (
              <Button
                variant="secondary"
                onClick={() => void recentQuery.fetchNextPage()}
                isLoading={recentQuery.isFetchingNextPage}
                loadingText={en.updates.loadingMore}
                disabled={cooldown.isLocked}
              >
                {en.updates.loadMore}
              </Button>
            ) : (
              <p className="text-xs text-slate-500 dark:text-slate-400">
                {en.updates.endOfTimeline}
              </p>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
