import { Navigate, Route, Routes } from 'react-router-dom';
import { AppShell } from '@/components/AppShell';
import { NotFoundPage } from '@/components/NotFoundPage';
import { AdminDoctorsPage } from '@/features/admin/AdminDoctorsPage';
import { AdminPatientsPage } from '@/features/admin/AdminPatientsPage';
import { ForgotPasswordPage } from '@/features/auth/ForgotPasswordPage';
import { LoginPage } from '@/features/auth/LoginPage';
import { PendingApprovalPage } from '@/features/auth/PendingApprovalPage';
import { RegisterPage } from '@/features/auth/RegisterPage';
import { ResetPasswordPage } from '@/features/auth/ResetPasswordPage';
import {
  GuestOnly,
  RequireAdmin,
  RequireAuth,
} from '@/features/auth/RouteGuards';
import { PatientsPage } from '@/features/patients/PatientsPage';
import { ProfilePage } from '@/features/profile/ProfilePage';
import { PatientDetailPage } from '@/features/updates/PatientDetailPage';
import { RecentActivityPage } from '@/features/updates/RecentActivityPage';

export function AppRoutes() {
  return (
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
            <Route path="/admin" element={<Navigate to="/admin/doctors" replace />} />
            <Route path="/admin/doctors" element={<AdminDoctorsPage />} />
            <Route path="/admin/patients" element={<AdminPatientsPage />} />
          </Route>
        </Route>
      </Route>

      <Route path="*" element={<NotFoundPage />} />
    </Routes>
  );
}
