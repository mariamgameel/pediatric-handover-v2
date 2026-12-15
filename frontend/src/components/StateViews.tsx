import type { ReactNode } from 'react';
import { AlertCircle, Inbox, RefreshCw } from 'lucide-react';
import { useI18n } from '@/i18n/I18nContext';
import { Button } from './Button';

export function Skeleton({ className = '' }: { className?: string }) {
  return (
    <div
      aria-hidden="true"
      className={`animate-pulse rounded-md bg-slate-200 dark:bg-slate-800 ${className}`}
    />
  );
}

export interface EmptyStateProps {
  title: string;
  description?: string;
  icon?: ReactNode;
  action?: ReactNode;
}

export function EmptyState({
  title,
  description,
  icon,
  action,
}: EmptyStateProps) {
  return (
    <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-slate-300 bg-white px-6 py-12 text-center dark:border-slate-700 dark:bg-slate-900">
      <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
        {icon ?? <Inbox className="h-6 w-6" aria-hidden="true" />}
      </div>
      <h2 className="text-base font-semibold text-slate-900 dark:text-slate-100">
        {title}
      </h2>
      {description && (
        <p className="mt-1 max-w-md text-sm text-slate-600 dark:text-slate-400">
          {description}
        </p>
      )}
      {action && <div className="mt-4">{action}</div>}
    </div>
  );
}

export interface ErrorStateProps {
  title: string;
  message: string;
  onRetry?: () => void;
  retryDisabled?: boolean;
  action?: ReactNode;
}

export function ErrorState({
  title,
  message,
  onRetry,
  retryDisabled = false,
  action,
}: ErrorStateProps) {
  const { t } = useI18n();

  return (
    <div
      role="alert"
      className="flex flex-col items-center justify-center rounded-xl border border-red-200 bg-red-50/60 px-6 py-10 text-center dark:border-red-900/70 dark:bg-red-950/30"
    >
      <div className="mb-3 flex h-11 w-11 items-center justify-center rounded-full bg-red-100 text-red-700 dark:bg-red-900/60 dark:text-red-300">
        <AlertCircle className="h-5 w-5" aria-hidden="true" />
      </div>
      <h2 className="text-base font-semibold text-red-950 dark:text-red-100">
        {title}
      </h2>
      <p className="mt-1 max-w-md text-sm text-red-800 dark:text-red-200">
        {message}
      </p>
      <div className="mt-4 flex flex-wrap justify-center gap-3">
        {onRetry && (
          <Button
            variant="secondary"
            onClick={onRetry}
            disabled={retryDisabled}
            leftIcon={<RefreshCw className="h-4 w-4" aria-hidden="true" />}
          >
            {t.app.retry}
          </Button>
        )}
        {action}
      </div>
    </div>
  );
}
