import { lazy, Suspense } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import { AppShell } from '@/components/AppShell';
import { PageSpinner } from '@/components/Spinner';
import {
  GuestOnly,
  RequireAdmin,
  RequireAuth,
} from '@/features/auth/RouteGuards';

const LoginPage = lazy(() =>
  import('@/features/auth/LoginPage').then((m) => ({ default: m.LoginPage })),
);
const RegisterPage = lazy(() =>
  import('@/features/auth/RegisterPage').then((m) => ({
    default: m.RegisterPage,
  })),
);
const PendingApprovalPage = lazy(() =>
  import('@/features/auth/PendingApprovalPage').then((m) => ({
    default: m.PendingApprovalPage,
  })),
);
const ForgotPasswordPage = lazy(() =>
  import('@/features/auth/ForgotPasswordPage').then((m) => ({
    default: m.ForgotPasswordPage,
  })),
);
const ResetPasswordPage = lazy(() =>
  import('@/features/auth/ResetPasswordPage').then((m) => ({
    default: m.ResetPasswordPage,
  })),
);
const RecentActivityPage = lazy(() =>
  import('@/features/updates/RecentActivityPage').then((m) => ({
    default: m.RecentActivityPage,
  })),
);
const PatientsPage = lazy(() =>
  import('@/features/patients/PatientsPage').then((m) => ({
    default: m.PatientsPage,
  })),
);
const PatientDetailPage = lazy(() =>
  import('@/features/updates/PatientDetailPage').then((m) => ({
    default: m.PatientDetailPage,
  })),
);
const ProfilePage = lazy(() =>
  import('@/features/profile/ProfilePage').then((m) => ({
    default: m.ProfilePage,
  })),
);
const AdminDoctorsPage = lazy(() =>
  import('@/features/admin/AdminDoctorsPage').then((m) => ({
    default: m.AdminDoctorsPage,
  })),
);
const AdminPatientsPage = lazy(() =>
  import('@/features/admin/AdminPatientsPage').then((m) => ({
    default: m.AdminPatientsPage,
  })),
);
const AdminAuditLogsPage = lazy(() =>
  import('@/features/admin/AdminAuditLogsPage').then((m) => ({
    default: m.AdminAuditLogsPage,
  })),
);
const AdminShiftsPage = lazy(() =>
  import('@/features/admin/AdminShiftsPage').then((m) => ({
    default: m.AdminShiftsPage,
  })),
);
const NotFoundPage = lazy(() =>
  import('@/components/NotFoundPage').then((m) => ({
    default: m.NotFoundPage,
  })),
);

export function AppRoutes() {
  return (
    <Suspense fallback={<PageSpinner />}>
      <Routes>
        {/* Public / Guest-only auth routes */}
        <Route element={<GuestOnly />}>
          <Route path="/login" element={<LoginPage />} />
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/forgot-password" element={<ForgotPasswordPage />} />
          <Route path="/reset-password" element={<ResetPasswordPage />} />
        </Route>

        <Route path="/pending-approval" element={<PendingApprovalPage />} />

        {/* Authenticated doctor routes */}
        <Route element={<RequireAuth />}>
          <Route element={<AppShell />}>
            <Route index element={<Navigate to="/activity" replace />} />
            <Route path="/activity" element={<RecentActivityPage />} />
            <Route path="/patients" element={<PatientsPage />} />
            <Route path="/patients/:patientId" element={<PatientDetailPage />} />
            <Route path="/profile" element={<ProfilePage />} />

            {/* Admin-only routes */}
            <Route element={<RequireAdmin />}>
              <Route
                path="/admin"
                element={<Navigate to="/admin/doctors" replace />}
              />
              <Route path="/admin/doctors" element={<AdminDoctorsPage />} />
              <Route path="/admin/patients" element={<AdminPatientsPage />} />
              <Route path="/admin/shifts" element={<AdminShiftsPage />} />
              <Route path="/admin/audit-logs" element={<AdminAuditLogsPage />} />
            </Route>
          </Route>
        </Route>

        <Route path="*" element={<NotFoundPage />} />
      </Routes>
    </Suspense>
  );
}
