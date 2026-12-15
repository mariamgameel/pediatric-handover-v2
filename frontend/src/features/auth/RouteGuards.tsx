import type { ReactNode } from 'react';
import { Navigate, Outlet, useLocation } from 'react-router-dom';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { PageSpinner } from '@/components/Spinner';
import { useI18n } from '@/i18n/I18nContext';
import { useAuth } from './AuthContext';

export function RequireAuth({ children }: { children?: ReactNode }) {
  const { isAuthenticated, isBootstrapping, bootstrapError, retryBootstrap, signOut } =
    useAuth();
  const { t } = useI18n();
  const location = useLocation();

  if (isBootstrapping) {
    return <PageSpinner label={t.session.checkingSession} />;
  }

  if (bootstrapError) {
    return (
      <div className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4">
        <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
          <Alert variant="error">{bootstrapError}</Alert>
          <div className="flex flex-wrap gap-3">
            <Button onClick={retryBootstrap}>{t.app.retry}</Button>
            <Button variant="secondary" onClick={() => void signOut()}>
              {t.nav.signOut}
            </Button>
          </div>
        </div>
      </div>
    );
  }

  if (!isAuthenticated) {
    return <Navigate to="/login" state={{ from: location.pathname }} replace />;
  }

  return children ? <>{children}</> : <Outlet />;
}

export function RequireAdmin({ children }: { children?: ReactNode }) {
  const { doctor, isBootstrapping } = useAuth();
  const { t } = useI18n();

  if (isBootstrapping) {
    return <PageSpinner label={t.session.checkingSession} />;
  }

  if (!doctor?.is_admin) {
    return <Navigate to="/activity" replace />;
  }

  return children ? <>{children}</> : <Outlet />;
}

export function GuestOnly({ children }: { children?: ReactNode }) {
  const { isAuthenticated, isBootstrapping } = useAuth();
  const { t } = useI18n();

  if (isBootstrapping) {
    return <PageSpinner label={t.session.checkingSession} />;
  }

  if (isAuthenticated) {
    return <Navigate to="/activity" replace />;
  }

  return children ? <>{children}</> : <Outlet />;
}
