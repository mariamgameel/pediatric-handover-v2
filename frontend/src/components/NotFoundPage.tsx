import { Link } from 'react-router-dom';
import { useAuth } from '@/features/auth/AuthContext';
import { useI18n } from '@/i18n/I18nContext';

export function NotFoundPage() {
  const { isAuthenticated } = useAuth();
  const { t } = useI18n();

  return (
    <div className="flex min-h-screen flex-col items-center justify-center bg-slate-50 px-4 text-center dark:bg-slate-950">
      <div className="max-w-md space-y-4 rounded-2xl border border-slate-200 bg-white p-8 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <p className="font-mono text-sm font-semibold text-clinical-600 dark:text-clinical-400">
          404
        </p>
        <h1 className="text-xl font-semibold text-slate-900 dark:text-slate-100">
          {t.app.notFoundTitle}
        </h1>
        <p className="text-sm text-slate-600 dark:text-slate-400">
          {t.app.notFoundDescription}
        </p>
        <Link
          to={isAuthenticated ? '/activity' : '/login'}
          className="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-clinical-600 px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-clinical-700 dark:bg-clinical-500 dark:text-slate-950"
        >
          {isAuthenticated ? t.app.returnToPatients : t.app.returnToLogin}
        </Link>
      </div>
    </div>
  );
}
