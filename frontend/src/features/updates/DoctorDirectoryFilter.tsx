import { useEffect, useId, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Check, ChevronDown, Search, User, UserX, X } from 'lucide-react';
import * as doctorsApi from '@/api/doctors';
import { queryKeys } from '@/api/queryKeys';
import type { DoctorDirectoryEntry } from '@/api/types';
import { Skeleton } from '@/components/StateViews';
import { useDebounce } from '@/hooks/useDebounce';
import { useI18n } from '@/i18n/I18nContext';

export interface DoctorDirectoryFilterProps {
  selectedDoctorId: string;
  selectedDoctorLabel?: string;
  onSelect: (entry: DoctorDirectoryEntry | null) => void;
}

export function DoctorDirectoryFilter({
  selectedDoctorId,
  selectedDoctorLabel,
  onSelect,
}: DoctorDirectoryFilterProps) {
  const { t } = useI18n();
  const triggerId = useId();
  const listboxId = useId();
  const containerRef = useRef<HTMLDivElement | null>(null);
  const searchInputRef = useRef<HTMLInputElement | null>(null);

  const [open, setOpen] = useState(false);
  const [searchInput, setSearchInput] = useState('');
  const debouncedSearch = useDebounce(searchInput, 300);

  const directoryQuery = useQuery({
    queryKey: queryKeys.doctors.directory({
      search: debouncedSearch.trim() || undefined,
      per_page: 20,
    }),
    queryFn: () =>
      doctorsApi.listDoctorDirectory({
        search: debouncedSearch.trim() || undefined,
        per_page: 20,
      }),
    enabled: open,
    staleTime: 60_000,
  });

  useEffect(() => {
    if (!open) {
      return;
    }

    searchInputRef.current?.focus();

    const handlePointerDown = (event: MouseEvent) => {
      if (
        containerRef.current &&
        !containerRef.current.contains(event.target as Node)
      ) {
        setOpen(false);
      }
    };

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        setOpen(false);
      }
    };

    document.addEventListener('mousedown', handlePointerDown);
    document.addEventListener('keydown', handleKeyDown);

    return () => {
      document.removeEventListener('mousedown', handlePointerDown);
      document.removeEventListener('keydown', handleKeyDown);
    };
  }, [open]);

  const entries = directoryQuery.data?.data ?? [];

  const displayLabel = selectedDoctorId
    ? selectedDoctorLabel || selectedDoctorId
    : t.updates.filterAuthorPlaceholder;

  return (
    <div ref={containerRef} className="relative flex-1 space-y-1">
      <label
        htmlFor={triggerId}
        className="flex items-center gap-1.5 text-xs font-medium text-slate-700 dark:text-slate-300"
      >
        <User className="h-3.5 w-3.5" aria-hidden="true" />
        <span>{t.updates.filterAuthorLabel}</span>
      </label>

      <div className="relative flex items-center">
        <button
          id={triggerId}
          type="button"
          role="combobox"
          aria-expanded={open}
          aria-controls={listboxId}
          aria-haspopup="listbox"
          onClick={() => setOpen((prev) => !prev)}
          className={[
            'flex min-h-[44px] w-full items-center justify-between gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-start text-sm transition-colors',
            'focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none',
            'dark:border-slate-700 dark:bg-slate-950 dark:focus:border-clinical-400',
            selectedDoctorId
              ? 'pe-14 font-medium text-slate-900 dark:text-slate-100'
              : 'text-slate-500 dark:text-slate-400',
          ].join(' ')}
        >
          <span className="truncate">{displayLabel}</span>
          <ChevronDown
            className="h-4 w-4 shrink-0 text-slate-400"
            aria-hidden="true"
          />
        </button>

        {selectedDoctorId && (
          <button
            type="button"
            onClick={(e) => {
              e.stopPropagation();
              onSelect(null);
              setSearchInput('');
            }}
            aria-label={t.updates.filterAuthorClear}
            className="absolute end-8 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-md text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 dark:hover:text-slate-200"
          >
            <X className="h-4 w-4" aria-hidden="true" />
          </button>
        )}
      </div>

      {open && (
        <div className="absolute start-0 top-full z-30 mt-1.5 w-full min-w-[260px] rounded-xl border border-slate-200 bg-white shadow-lg dark:border-slate-700 dark:bg-slate-900">
          <div className="border-b border-slate-200 p-2 dark:border-slate-800">
            <div className="relative">
              <Search
                className="pointer-events-none absolute start-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
                aria-hidden="true"
              />
              <input
                ref={searchInputRef}
                type="search"
                value={searchInput}
                onChange={(e) => setSearchInput(e.target.value)}
                placeholder={t.updates.filterAuthorSearchPlaceholder}
                aria-label={t.updates.filterAuthorSearchPlaceholder}
                maxLength={100}
                className="block min-h-[38px] w-full rounded-lg border border-slate-300 bg-white py-1.5 pe-3 ps-8 text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500"
              />
            </div>
          </div>

          <ul
            id={listboxId}
            role="listbox"
            aria-label={t.updates.filterAuthorLabel}
            className="max-h-60 overflow-y-auto p-1.5 text-sm"
          >
            <li role="option" aria-selected={!selectedDoctorId}>
              <button
                type="button"
                onClick={() => {
                  onSelect(null);
                  setOpen(false);
                }}
                className={[
                  'flex min-h-[40px] w-full items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-start transition-colors',
                  !selectedDoctorId
                    ? 'bg-clinical-50 font-medium text-clinical-900 dark:bg-clinical-950/60 dark:text-clinical-100'
                    : 'text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
                ].join(' ')}
              >
                <span>{t.updates.filterAuthorAll}</span>
                {!selectedDoctorId && (
                  <Check className="h-4 w-4 shrink-0 text-clinical-600 dark:text-clinical-400" aria-hidden="true" />
                )}
              </button>
            </li>

            {directoryQuery.isLoading ? (
              <li className="space-y-2 px-2.5 py-2" aria-busy="true">
                <Skeleton className="h-5 w-40" />
                <Skeleton className="h-5 w-32" />
              </li>
            ) : directoryQuery.isError ? (
              <li className="flex items-center justify-between gap-2 px-2.5 py-2 text-xs text-red-700 dark:text-red-300">
                <span>{t.updates.filterAuthorError}</span>
                <button
                  type="button"
                  onClick={() => void directoryQuery.refetch()}
                  className="font-semibold underline"
                >
                  {t.app.retry}
                </button>
              </li>
            ) : entries.length === 0 ? (
              <li className="px-2.5 py-3 text-center text-xs text-slate-500 dark:text-slate-400">
                {t.updates.filterAuthorEmpty}
              </li>
            ) : (
              entries.map((entry) => {
                const isSelected = selectedDoctorId === entry.doctor_id;
                return (
                  <li
                    key={entry.doctor_id}
                    role="option"
                    aria-selected={isSelected}
                  >
                    <button
                      type="button"
                      onClick={() => {
                        onSelect(entry);
                        setOpen(false);
                      }}
                      className={[
                        'flex min-h-[42px] w-full items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-start transition-colors',
                        isSelected
                          ? 'bg-clinical-50 text-clinical-900 dark:bg-clinical-950/60 dark:text-clinical-100'
                          : 'text-slate-800 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800',
                      ].join(' ')}
                    >
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <span className="truncate font-medium">
                            {entry.full_name}
                          </span>
                          {entry.is_deactivated && (
                            <span className="inline-flex items-center gap-1 rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                              <UserX className="h-2.5 w-2.5" aria-hidden="true" />
                              <span>{t.updates.authorDeactivatedBadge}</span>
                            </span>
                          )}
                        </div>
                        <p className="font-mono text-[11px] text-slate-500 dark:text-slate-400">
                          <bdi dir="ltr">{entry.doctor_id}</bdi>
                        </p>
                      </div>

                      {isSelected && (
                        <Check
                          className="h-4 w-4 shrink-0 text-clinical-600 dark:text-clinical-400"
                          aria-hidden="true"
                        />
                      )}
                    </button>
                  </li>
                );
              })
            )}
          </ul>
        </div>
      )}
    </div>
  );
}
