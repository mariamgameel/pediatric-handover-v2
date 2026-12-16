import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { BarChart3, Download, Info } from 'lucide-react';
import * as adminShiftsApi from '@/api/adminShifts';
import { getErrorMessage } from '@/api/errors';
import { queryKeys } from '@/api/queryKeys';
import { Button } from '@/components/Button';
import { EmptyState, ErrorState, Skeleton } from '@/components/StateViews';
import { useToast } from '@/components/ToastProvider';
import { useI18n } from '@/i18n/I18nContext';
import { getHospitalTodayIsoDate } from '@/lib/datetime';

export function MonthlyHoursReportPanel() {
  const { t, formatMessage } = useI18n();
  const { showToast } = useToast();

  const [month, setMonth] = useState<string>(() =>
    getHospitalTodayIsoDate().slice(0, 7),
  );
  const [exporting, setExporting] = useState<boolean>(false);

  const reportQuery = useQuery({
    queryKey: queryKeys.adminShifts.monthlyReport(month),
    queryFn: ({ signal }) => adminShiftsApi.getMonthlyShiftReport(month, signal),
    placeholderData: keepPreviousData,
  });

  const report = reportQuery.data?.data ?? null;

  const handleExportCsv = async () => {
    setExporting(true);
    try {
      const { blob, filename } = await adminShiftsApi.exportMonthlyShiftReportCsv(month);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);
      showToast(t.admin.shifts.report.exportedToast, 'success');
    } catch {
      showToast(t.admin.shifts.report.exportErrorToast, 'error');
    } finally {
      setExporting(false);
    }
  };

  return (
    <section
      data-testid="monthly-hours-report-panel"
      aria-label={t.admin.shifts.report.title}
      className="space-y-4"
    >
      {/* Header & Controls */}
      <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-slate-800 dark:bg-slate-900">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div className="space-y-1">
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="text-lg font-semibold text-slate-900 dark:text-slate-100">
                {t.admin.shifts.report.title}
              </h2>
              <span
                data-testid="scheduled-hours-basis-badge"
                className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-950/70 dark:text-amber-200"
              >
                <Info className="h-3.5 w-3.5" aria-hidden="true" />
                <span>{t.admin.shifts.report.basisBadge}</span>
              </span>
            </div>
            <p className="text-xs text-slate-600 dark:text-slate-400">
              {t.admin.shifts.report.subtitle}
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <label
              htmlFor="report-month-input"
              className="text-xs font-medium text-slate-600 dark:text-slate-400"
            >
              {t.admin.shifts.report.monthLabel}
            </label>
            <input
              id="report-month-input"
              type="month"
              value={month}
              onChange={(e) => {
                if (e.target.value) {
                  setMonth(e.target.value);
                }
              }}
              className="h-9 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 focus:border-clinical-600 focus:outline-none focus:ring-2 focus:ring-clinical-600/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
            />
            <Button
              type="button"
              variant="secondary"
              size="sm"
              disabled={exporting || reportQuery.isPending}
              onClick={() => void handleExportCsv()}
            >
              <Download className="h-4 w-4" aria-hidden="true" />
              <span>
                {exporting
                  ? t.admin.shifts.report.exportingCsv
                  : t.admin.shifts.report.exportCsv}
              </span>
            </Button>
          </div>
        </div>
      </div>

      {/* Report Table / States */}
      {reportQuery.isPending ? (
        <div className="space-y-2 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
          <Skeleton className="h-8 w-full" />
          <Skeleton className="h-8 w-full" />
          <Skeleton className="h-8 w-full" />
        </div>
      ) : reportQuery.isError ? (
        <ErrorState
          title={t.admin.shifts.report.errorTitle}
          message={getErrorMessage(reportQuery.error)}
          onRetry={() => void reportQuery.refetch()}
        />
      ) : !report || report.doctors.length === 0 ? (
        <EmptyState
          icon={<BarChart3 className="h-7 w-7" aria-hidden="true" />}
          title={t.admin.shifts.report.emptyTitle}
          description={t.admin.shifts.report.emptyDescription}
        />
      ) : (
        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-2xs dark:border-slate-800 dark:bg-slate-900">
          <table className="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
            <thead className="bg-slate-50 dark:bg-slate-900/80">
              <tr>
                <th
                  scope="col"
                  className="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                >
                  {t.admin.shifts.report.columnDoctor}
                </th>
                <th
                  scope="col"
                  className="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                >
                  {t.admin.shifts.report.columnShifts}
                </th>
                <th
                  scope="col"
                  className="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                >
                  {t.admin.shifts.report.columnBreakdown}
                </th>
                <th
                  scope="col"
                  className="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                >
                  {t.admin.shifts.report.columnScheduledHours}
                </th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200 dark:divide-slate-800">
              {report.doctors.map((row) => (
                <tr key={row.doctor_id} data-testid={`report-row-${row.doctor_id}`}>
                  <td className="px-4 py-3">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-slate-900 dark:text-slate-100">
                        {row.full_name}
                      </span>
                      <bdi
                        dir="ltr"
                        className="font-mono text-xs text-slate-500 dark:text-slate-400"
                      >
                        {row.doctor_id}
                      </bdi>
                      {row.is_deactivated && (
                        <span className="rounded-full bg-slate-200 px-2 py-0.5 text-[11px] font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                          {t.admin.shifts.deactivatedDoctorTag}
                        </span>
                      )}
                    </div>
                  </td>
                  <td className="px-4 py-3 font-mono text-slate-700 dark:text-slate-300">
                    {row.shifts_count}
                  </td>
                  <td className="px-4 py-3 font-mono text-xs text-slate-600 dark:text-slate-400">
                    <bdi dir="ltr">
                      {row.by_type.morning.hours.toFixed(2)}h /{' '}
                      {row.by_type.evening.hours.toFixed(2)}h /{' '}
                      {row.by_type.night.hours.toFixed(2)}h /{' '}
                      {row.by_type.custom.hours.toFixed(2)}h
                    </bdi>
                  </td>
                  <td className="px-4 py-3 text-end font-mono font-semibold text-slate-900 dark:text-slate-100">
                    {formatMessage(t.admin.shifts.report.hoursUnit, {
                      hours: row.scheduled_hours.toFixed(2),
                    })}
                  </td>
                </tr>
              ))}
            </tbody>
            <tfoot className="bg-slate-50 font-semibold dark:bg-slate-800/60">
              <tr>
                <td className="px-4 py-3 text-slate-900 dark:text-slate-100">
                  {formatMessage(t.admin.shifts.report.totalsLabel, {
                    doctors: report.totals.doctors_count,
                  })}
                </td>
                <td className="px-4 py-3 font-mono text-slate-900 dark:text-slate-100">
                  {report.totals.shifts_count}
                </td>
                <td className="px-4 py-3 text-xs text-slate-500 dark:text-slate-400">
                  {t.admin.shifts.report.basisBadge}
                </td>
                <td className="px-4 py-3 text-end font-mono text-slate-900 dark:text-slate-100">
                  {formatMessage(t.admin.shifts.report.hoursUnit, {
                    hours: report.totals.scheduled_hours.toFixed(2),
                  })}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      )}
    </section>
  );
}
