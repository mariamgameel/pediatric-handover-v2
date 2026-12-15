import { Link, useLocation } from 'react-router-dom';
import { Clock } from 'lucide-react';
import { useI18n } from '@/i18n/I18nContext';
import { AuthLayout } from './AuthLayout';

interface PendingApprovalLocationState {
  email?: string;
  message?: string | null;
}

export function PendingApprovalPage() {
  const location = useLocation();
  const { t } = useI18n();
  const state = location.state as PendingApprovalLocationState | null;

  return (
    <AuthLayout title={t.auth.pendingApproval.title}>
      <div className="space-y-5">
        <div className="inline-flex items-center gap-2 rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200">
          <Clock className="h-3.5 w-3.5" aria-hidden="true" />
          <span>{t.auth.pendingApproval.badge}</span>
        </div>

        <p className="text-sm leading-relaxed text-slate-700 dark:text-slate-300">
          {state?.message || t.auth.pendingApproval.defaultDescription}
        </p>

        {state?.email && (
          <div className="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm dark:border-slate-700 dark:bg-slate-800/60">
            <p className="text-xs font-medium text-slate-500 dark:text-slate-400">
              {t.auth.pendingApproval.registeredEmailLabel}
            </p>
            <p className="mt-0.5 font-medium text-slate-900 dark:text-slate-100">
              <bdi dir="ltr">{state.email}</bdi>
            </p>
          </div>
        )}

        <div className="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-4 dark:border-slate-800 dark:bg-slate-800/40">
          <h2 className="text-xs font-semibold uppercase tracking-wide text-slate-600 dark:text-slate-400">
            {t.auth.pendingApproval.nextStepsTitle}
          </h2>
          <ol className="list-decimal space-y-1.5 ps-4 text-sm text-slate-700 dark:text-slate-300">
            <li>{t.auth.pendingApproval.step1}</li>
            <li>{t.auth.pendingApproval.step2}</li>
            <li>{t.auth.pendingApproval.step3}</li>
          </ol>
        </div>

        <Link
          to="/login"
          className="inline-flex min-h-[44px] w-full items-center justify-center rounded-lg bg-clinical-600 px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-clinical-700 dark:bg-clinical-500 dark:text-slate-950 dark:hover:bg-clinical-400"
        >
          {t.auth.pendingApproval.backToLogin}
        </Link>
      </div>
    </AuthLayout>
  );
}
