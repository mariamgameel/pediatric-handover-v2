import { http, HttpResponse } from 'msw';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type { AdminDoctor, Doctor, Patient } from '@/api/types';
import { en } from '@/i18n/en';
import { setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const adminUser: Doctor = {
  doctor_id: 'DOC-ADMIN',
  full_name: 'Dr. Omar Karim',
  email: 'admin@hospital.org',
  phone_number: '+201001112222',
  is_admin: true,
  is_approved: true,
  is_google_linked: false,
  has_password: true,
  approved_at: '2026-09-01T08:00:00Z',
  last_login_at: '2026-12-15T09:00:00Z',
  created_at: '2026-09-01T07:00:00Z',
  updated_at: '2026-12-15T09:00:00Z',
};

const nonAdminUser: Doctor = {
  ...adminUser,
  doctor_id: 'DOC-REG',
  full_name: 'Dr. Regular',
  email: 'reg@hospital.org',
  is_admin: false,
};

const pendingDoctorRow: AdminDoctor = {
  doctor_id: 'DOC-PEND-1',
  full_name: 'Dr. Mona Pending',
  email: 'mona@hospital.org',
  phone_number: '+201009998888',
  is_admin: false,
  status: 'pending',
  has_password: true,
  has_google: false,
  approved_at: null,
  last_login_at: null,
  created_at: '2026-12-15T06:00:00Z',
  updated_at: '2026-12-15T06:00:00Z',
  deleted_at: null,
  clinical_updates_count: 0,
};

const activeSelfRow: AdminDoctor = {
  doctor_id: 'DOC-ADMIN',
  full_name: 'Dr. Omar Karim',
  email: 'admin@hospital.org',
  phone_number: '+201001112222',
  is_admin: true,
  status: 'active',
  has_password: true,
  has_google: false,
  approved_at: '2026-09-01T08:00:00Z',
  last_login_at: '2026-12-15T09:00:00Z',
  created_at: '2026-09-01T07:00:00Z',
  updated_at: '2026-12-15T09:00:00Z',
  deleted_at: null,
  clinical_updates_count: 14,
};

const deactivatedDoctorRow: AdminDoctor = {
  doctor_id: 'DOC-DEACT-1',
  full_name: 'Dr. Hany Inactive',
  email: 'hany@hospital.org',
  phone_number: null,
  is_admin: false,
  status: 'deactivated',
  has_password: true,
  has_google: true,
  approved_at: '2026-08-01T08:00:00Z',
  last_login_at: '2026-11-01T08:00:00Z',
  created_at: '2026-08-01T07:00:00Z',
  updated_at: '2026-12-01T08:00:00Z',
  deleted_at: '2026-12-01T08:00:00Z',
  clinical_updates_count: 8,
};

const samplePatient: Patient = {
  patient_id: 'PAT-4001',
  full_name: 'Nour Hassan',
  date_of_birth: '2022-03-14',
  gender: 'female',
  created_at: '2026-11-01T10:00:00Z',
  updated_at: '2026-11-01T10:00:00Z',
};

function setupUser(user: Doctor) {
  setAuthToken('phase4-token');
  server.use(
    http.get('/api/v1/auth/me', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: { doctor: user },
      }),
    ),
  );
}

describe('Phase 4 — Admin Doctors & Patients', () => {
  it('defaults to Pending tab when pending accounts exist, approves a doctor, and updates the nav pending badge', async () => {
    setupUser(adminUser);

    let doctorsStore: AdminDoctor[] = [
      { ...pendingDoctorRow },
      { ...activeSelfRow },
      { ...deactivatedDoctorRow },
    ];

    server.use(
      http.get('/api/v1/admin/doctors', ({ request }) => {
        const url = new URL(request.url);
        const status = url.searchParams.get('status') ?? 'active';
        const perPage = Number(url.searchParams.get('per_page') ?? '20');

        const filtered =
          status === 'all'
            ? doctorsStore
            : doctorsStore.filter((d) => d.status === status);

        return HttpResponse.json({
          success: true,
          message: null,
          data: filtered.slice(0, perPage),
          meta: {
            current_page: 1,
            per_page: perPage,
            total: filtered.length,
            last_page: Math.max(1, Math.ceil(filtered.length / perPage)),
          },
        });
      }),
      http.post('/api/v1/admin/doctors/DOC-PEND-1/approve', () => {
        const approved: AdminDoctor = {
          ...pendingDoctorRow,
          status: 'active',
          approved_at: '2026-12-15T10:00:00Z',
        };
        doctorsStore = doctorsStore.map((d) =>
          d.doctor_id === 'DOC-PEND-1' ? approved : d,
        );
        return HttpResponse.json({
          success: true,
          message: 'Doctor approved successfully.',
          data: { doctor: approved },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/admin/doctors'] });

    // Pending badge shows 1 and Pending tab is selected by default
    await waitFor(() => {
      expect(screen.getByTestId('pending-approvals-badge')).toHaveTextContent('1');
    });
    expect(screen.getByText('Dr. Mona Pending')).toBeInTheDocument();

    // Approve pending doctor
    const row = screen.getByTestId('doctor-row-DOC-PEND-1');
    await user.click(
      within(row).getByRole('button', { name: en.admin.doctors.approveAction }),
    );

    // Pending badge disappears once count drops to 0
    await waitFor(() => {
      expect(
        screen.queryByTestId('pending-approvals-badge'),
      ).not.toBeInTheDocument();
    });
  });

  it('disables deactivate on own row and shows only Restore on deactivated rows', async () => {
    setupUser(adminUser);

    server.use(
      http.get('/api/v1/admin/doctors', ({ request }) => {
        const url = new URL(request.url);
        const status = url.searchParams.get('status') ?? 'active';
        const items =
          status === 'pending'
            ? []
            : status === 'active'
              ? [activeSelfRow]
              : status === 'deactivated'
                ? [deactivatedDoctorRow]
                : [activeSelfRow, deactivatedDoctorRow];

        return HttpResponse.json({
          success: true,
          message: null,
          data: items,
          meta: {
            current_page: 1,
            per_page: 20,
            total: items.length,
            last_page: 1,
          },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/admin/doctors'] });

    // With 0 pending doctors, defaults to Active tab
    await waitFor(() => {
      expect(screen.getByTestId('doctor-row-DOC-ADMIN')).toBeInTheDocument();
    });

    const selfRow = screen.getByTestId('doctor-row-DOC-ADMIN');
    expect(
      within(selfRow).getByRole('button', {
        name: en.admin.doctors.deactivateAction,
      }),
    ).toBeDisabled();

    // Switch to Deactivated tab
    await user.click(
      screen.getByRole('tab', { name: en.admin.doctors.tabs.deactivated }),
    );

    await waitFor(() => {
      expect(screen.getByTestId('doctor-row-DOC-DEACT-1')).toBeInTheDocument();
    });

    const deactivatedRow = screen.getByTestId('doctor-row-DOC-DEACT-1');
    expect(
      within(deactivatedRow).getByRole('button', {
        name: en.admin.doctors.restoreAction,
      }),
    ).toBeEnabled();
    expect(
      within(deactivatedRow).queryByRole('button', {
        name: en.admin.doctors.approveAction,
      }),
    ).not.toBeInTheDocument();
  });

  it('edits a patient without ever sending patient_id and handles 409 patient_has_clinical_updates on delete', async () => {
    setupUser(adminUser);

    let receivedPutBody: Record<string, unknown> | null = null;

    server.use(
      http.get('/api/v1/admin/doctors', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [],
          meta: { current_page: 1, per_page: 1, total: 0, last_page: 1 },
        }),
      ),
      http.get('/api/v1/patients', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [samplePatient],
          meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
        }),
      ),
      http.put('/api/v1/admin/patients/PAT-4001', async ({ request }) => {
        receivedPutBody = (await request.json()) as Record<string, unknown>;
        return HttpResponse.json({
          success: true,
          message: 'Patient updated successfully.',
          data: {
            patient: {
              ...samplePatient,
              full_name: String(receivedPutBody.full_name),
              date_of_birth: String(receivedPutBody.date_of_birth),
              gender: receivedPutBody.gender as 'male' | 'female',
            },
          },
        });
      }),
      http.delete('/api/v1/admin/patients/PAT-4001', () =>
        HttpResponse.json(
          {
            success: false,
            message: 'Cannot delete patient because clinical updates exist.',
            error: { code: 'patient_has_clinical_updates' },
          },
          { status: 409 },
        ),
      ),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/admin/patients'] });

    await waitFor(() => {
      expect(screen.getByTestId('admin-patient-row-PAT-4001')).toBeInTheDocument();
    });

    // 1. Edit patient — patient_id must be read-only and NEVER sent in PUT body
    const patientRow = screen.getByTestId('admin-patient-row-PAT-4001');
    await user.click(
      within(patientRow).getByRole('button', {
        name: en.admin.patients.editAction,
      }),
    );

    const editDialog = screen.getByRole('dialog');
    const idField = within(editDialog).getByLabelText(/patient id/i);
    expect(idField).toBeDisabled();
    expect(idField).toHaveAttribute('readonly');

    const nameField = within(editDialog).getByLabelText(/full name/i);
    await user.clear(nameField);
    await user.type(nameField, 'Nour Hassan Updated');
    await user.click(
      within(editDialog).getByRole('button', {
        name: en.admin.patients.editSubmit,
      }),
    );

    await waitFor(() => {
      expect(receivedPutBody).not.toBeNull();
    });

    expect(receivedPutBody).toEqual({
      full_name: 'Nour Hassan Updated',
      date_of_birth: '2022-03-14',
      gender: 'female',
    });
    expect(receivedPutBody).not.toHaveProperty('patient_id');

    // 2. Delete patient -> requires typing PAT-4001 -> 409 shows permanent records message
    await user.click(
      within(patientRow).getByRole('button', {
        name: en.admin.patients.deleteAction,
      }),
    );

    const deleteDialog = screen.getByRole('dialog');
    const confirmDeleteBtn = within(deleteDialog).getByRole('button', {
      name: en.admin.patients.deleteConfirmAction,
    });
    expect(confirmDeleteBtn).toBeDisabled();

    await user.type(
      within(deleteDialog).getByLabelText(/type PAT-4001 to confirm deletion/i),
      'PAT-4001',
    );
    expect(confirmDeleteBtn).toBeEnabled();
    await user.click(confirmDeleteBtn);

    await waitFor(() => {
      expect(
        within(deleteDialog).getByText(
          'This patient has clinical updates and cannot be deleted. Clinical records are permanent.',
        ),
      ).toBeInTheDocument();
    });
  });

  it('redirects non-admin doctors away from /admin/patients', async () => {
    setupUser(nonAdminUser);

    server.use(
      http.get('/api/v1/updates/recent', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [],
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
          },
        }),
      ),
    );

    renderApp(undefined, { initialEntries: ['/admin/patients'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.activity.title }),
      ).toBeInTheDocument();
    });

    expect(screen.queryByText(en.nav.adminSection)).not.toBeInTheDocument();
  });
});
