import { useEffect, useRef, useState } from 'react';
import { NavLink, Outlet } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  Activity,
  CalendarDays,
  LogOut,
  Menu,
  Moon,
  ScrollText,
  ShieldCheck,
  Stethoscope,
  Sun,
  UserCircle,
  UserCog,
  Users,
  X,
} from 'lucide-react';
import * as adminDoctorsApi from '@/api/adminDoctors';
import { queryKeys } from '@/api/queryKeys';
import { LanguageToggle } from '@/components/LanguageToggle';
import { useAuth } from '@/features/auth/AuthContext';
import { useTheme } from '@/hooks/useTheme';
import { useI18n } from '@/i18n/I18nContext';

interface NavItem {
  to: string;
  label: string;
  icon: typeof Users;
  showPendingBadge?: boolean;
}

function navLinkClasses(isActive: boolean): string {
  return [
    'flex min-h-[44px] items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-colors',
    isActive
      ? 'bg-clinical-100 text-clinical-900 dark:bg-clinical-900/70 dark:text-clinical-100'
      : 'text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800/80',
  ].join(' ');
}

export function AppShell() {
  const { doctor, signOut } = useAuth();
  const { theme, toggleTheme } = useTheme();
  const { t, formatMessage } = useI18n();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  const doctorNavItems: ReadonlyArray<NavItem> = [
    { to: '/activity', label: t.nav.activity, icon: Activity },
    { to: '/patients', label: t.nav.patients, icon: Users },
    { to: '/profile', label: t.nav.profile, icon: UserCircle },
  ];

  const adminNavItems: ReadonlyArray<NavItem> = [
    {
      to: '/admin/doctors',
      label: t.nav.adminDoctors,
      icon: ShieldCheck,
      showPendingBadge: true,
    },
    { to: '/admin/patients', label: t.nav.adminPatients, icon: UserCog },
    { to: '/admin/shifts', label: t.nav.adminShifts, icon: CalendarDays },
    { to: '/admin/audit-logs', label: t.nav.adminAuditLogs, icon: ScrollText },
  ];
  const mobileDrawerRef = useRef<HTMLElement | null>(null);
  const menuButtonRef = useRef<HTMLButtonElement | null>(null);

  const isAdmin = Boolean(doctor?.is_admin);

  const pendingCountQuery = useQuery({
    queryKey: queryKeys.adminDoctors.pendingCount(),
    queryFn: () => adminDoctorsApi.getPendingDoctorsCount(),
    enabled: isAdmin,
    refetchOnWindowFocus: true,
    staleTime: 30_000,
  });

  const pendingCount = pendingCountQuery.data ?? 0;

  useEffect(() => {
    if (!mobileMenuOpen) {
      return;
    }

    const drawer = mobileDrawerRef.current;
    const focusables = drawer
      ? Array.from(
          drawer.querySelectorAll<HTMLElement>(
            'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])',
          ),
        )
      : [];
    focusables[0]?.focus();

    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        setMobileMenuOpen(false);
        return;
      }

      if (event.key === 'Tab' && focusables.length > 0) {
        const first = focusables[0]!;
        const last = focusables[focusables.length - 1]!;
        if (event.shiftKey) {
          if (document.activeElement === first) {
            event.preventDefault();
            last.focus();
          }
        } else if (document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
    };

    document.addEventListener('keydown', onKeyDown);

    return () => {
      document.removeEventListener('keydown', onKeyDown);
      document.body.style.overflow = prevOverflow;
      menuButtonRef.current?.focus();
    };
  }, [mobileMenuOpen]);

  const closeMenu = () => setMobileMenuOpen(false);

  const renderSidebarContent = () => (
    <div className="flex h-full flex-col">
      <div className="flex items-center justify-between border-b border-slate-200 px-4 py-4 dark:border-slate-800">
        <div className="flex items-center gap-2.5">
          <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-clinical-600 text-white dark:bg-clinical-500 dark:text-slate-950">
            <Stethoscope className="h-5 w-5" aria-hidden="true" />
          </div>
          <div className="min-w-0 leading-tight">
            <p className="truncate text-sm font-semibold text-slate-900 dark:text-slate-100">
              {t.app.shortName}
            </p>
            <p className="truncate text-xs text-slate-500 dark:text-slate-400">
              {t.app.department}
            </p>
          </div>
        </div>

        <button
          type="button"
          onClick={closeMenu}
          aria-label={t.nav.closeMenu}
          className="flex h-11 w-11 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 lg:hidden dark:text-slate-400 dark:hover:bg-slate-800"
        >
          <X className="h-5 w-5" aria-hidden="true" />
        </button>
      </div>

      <nav
        className="flex-1 space-y-6 overflow-y-auto px-3 py-4"
        aria-label="Main navigation"
      >
        <div className="space-y-1">
          {doctorNavItems.map((item) => {
            const Icon = item.icon;
            return (
              <NavLink
                key={item.to}
                to={item.to}
                onClick={closeMenu}
                className={({ isActive }) => navLinkClasses(isActive)}
              >
                <span className="flex items-center gap-3">
                  <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />
                  <span>{item.label}</span>
                </span>
              </NavLink>
            );
          })}
        </div>

        {isAdmin && (
          <div className="space-y-1 border-t border-slate-200 pt-4 dark:border-slate-800">
            <p className="px-3 pb-1 text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              {t.nav.adminSection}
            </p>
            {adminNavItems.map((item) => {
              const Icon = item.icon;
              return (
                <NavLink
                  key={item.to}
                  to={item.to}
                  onClick={closeMenu}
                  className={({ isActive }) => navLinkClasses(isActive)}
                >
                  <span className="flex items-center gap-3">
                    <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />
                    <span>{item.label}</span>
                  </span>

                  {item.showPendingBadge && pendingCount > 0 && (
                    <span
                      data-testid="pending-approvals-badge"
                      aria-label={formatMessage(t.nav.pendingApprovalsCount, {
                        count: pendingCount,
                      })}
                      className="inline-flex min-w-[22px] items-center justify-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-900/70 dark:text-amber-100"
                    >
                      {pendingCount}
                    </span>
                  )}
                </NavLink>
              );
            })}
          </div>
        )}
      </nav>

      <div className="border-t border-slate-200 p-3 dark:border-slate-800">
        {doctor && (
          <div className="mb-3 rounded-lg bg-slate-50 px-3 py-2.5 dark:bg-slate-800/60">
            <div className="flex items-center justify-between gap-2">
              <p className="truncate text-sm font-semibold text-slate-900 dark:text-slate-100">
                {doctor.full_name}
              </p>
              {doctor.is_admin && (
                <span className="shrink-0 rounded-full bg-clinical-100 px-2 py-0.5 text-[11px] font-semibold text-clinical-800 dark:bg-clinical-900 dark:text-clinical-200">
                  {t.nav.adminBadge}
                </span>
              )}
            </div>
            <p className="truncate font-mono text-xs text-slate-500 dark:text-slate-400">
              <bdi dir="ltr">{doctor.doctor_id}</bdi>
            </p>
          </div>
        )}

        <div className="mb-2 flex items-center justify-between gap-2">
          <LanguageToggle />
          <button
            type="button"
            onClick={toggleTheme}
            aria-label={
              theme === 'dark'
                ? t.app.theme.toggleToLight
                : t.app.theme.toggleToDark
            }
            className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 transition-colors hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800"
          >
            {theme === 'dark' ? (
              <Sun className="h-4 w-4" aria-hidden="true" />
            ) : (
              <Moon className="h-4 w-4" aria-hidden="true" />
            )}
          </button>
        </div>

        <button
          type="button"
          onClick={() => void signOut()}
          className="flex min-h-[44px] w-full items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
        >
          <LogOut className="h-4 w-4 shrink-0 rtl:rotate-180" aria-hidden="true" />
          <span>{t.nav.signOut}</span>
        </button>
      </div>
    </div>
  );

  return (
    <div className="min-h-screen bg-slate-50 dark:bg-slate-950">
      <a
        href="#app-main"
        className="sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-clinical-600 focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-white"
      >
        {t.app.skipToContent}
      </a>

      {/* Mobile header */}
      <header className="sticky top-0 z-30 flex h-14 items-center justify-between border-b border-slate-200 bg-white px-3 lg:hidden dark:border-slate-800 dark:bg-slate-900">
        <button
          ref={menuButtonRef}
          type="button"
          onClick={() => setMobileMenuOpen(true)}
          aria-label={t.nav.openMenu}
          aria-expanded={mobileMenuOpen}
          className="relative flex h-11 w-11 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-800"
        >
          <Menu className="h-5 w-5" aria-hidden="true" />
          {isAdmin && pendingCount > 0 && (
            <span
              aria-hidden="true"
              className="absolute end-2 top-2 h-2.5 w-2.5 rounded-full bg-amber-500 ring-2 ring-white dark:ring-slate-900"
            />
          )}
        </button>

        <div className="flex items-center gap-2">
          <Stethoscope
            className="h-5 w-5 text-clinical-600 dark:text-clinical-400"
            aria-hidden="true"
          />
          <span className="text-sm font-semibold text-slate-900 dark:text-slate-100">
            {t.app.shortName}
          </span>
        </div>

        <div className="flex items-center gap-1">
          <LanguageToggle />
          <button
            type="button"
            onClick={toggleTheme}
            aria-label={
              theme === 'dark'
                ? t.app.theme.toggleToLight
                : t.app.theme.toggleToDark
            }
            className="flex h-11 w-11 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
          >
            {theme === 'dark' ? (
              <Sun className="h-4 w-4" aria-hidden="true" />
            ) : (
              <Moon className="h-4 w-4" aria-hidden="true" />
            )}
          </button>
        </div>
      </header>

      {/* Mobile navigation drawer */}
      {mobileMenuOpen && (
        <div className="fixed inset-0 z-40 lg:hidden" role="dialog" aria-modal="true" aria-label="Navigation menu">
          <div
            className="fixed inset-0 bg-slate-950/50 backdrop-blur-[1px]"
            onClick={closeMenu}
            aria-hidden="true"
          />
          <aside
            ref={mobileDrawerRef}
            className="fixed inset-y-0 start-0 w-72 max-w-[85vw] bg-white shadow-xl dark:bg-slate-900"
          >
            {renderSidebarContent()}
          </aside>
        </div>
      )}

      {/* Desktop persistent sidebar */}
      <aside className="fixed inset-y-0 start-0 hidden w-64 border-e border-slate-200 bg-white lg:block dark:border-slate-800 dark:bg-slate-900">
        {renderSidebarContent()}
      </aside>

      {/* Main content */}
      <main id="app-main" className="lg:ps-64">
        <div className="mx-auto max-w-5xl px-4 py-6 sm:px-6 lg:px-8">
          <Outlet />
        </div>
      </main>
    </div>
  );
}
