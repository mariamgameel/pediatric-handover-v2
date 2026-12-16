import { http, HttpResponse } from 'msw';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type { AdminDoctor, Doctor, DoctorShift } from '@/api/types';
import { en } from '@/i18n/en';
import { getHospitalTodayIsoDate } from '@/lib/datetime';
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
  last_login_at: '2026-12-16T09:00:00Z',
  created_at: '2026-09-01T07:00:00Z',
  updated_at: '2026-12-16T09:00:00Z',
};

const nonAdminUser: Doctor = {
  ...adminUser,
  doctor_id: 'DOC-REG',
  full_name: 'Dr. Regular',
  email: 'reg@hospital.org',
  is_admin: false,
};

const activeDoctors: AdminDoctor[] = [
  {
    doctor_id: 'DOC-1001',
    full_name: 'Dr. Nadia Hassan',
    email: 'nadia@hospital.org',
    phone_number: '+201001112233',
    is_admin: false,
    status: 'active',
    has_password: true,
    has_google: false,
    approved_at: '2026-09-01T08:00:00Z',
    last_login_at: '2026-12-16T08:00:00Z',
    created_at: '2026-09-01T07:00:00Z',
    updated_at: '2026-12-16T08:00:00Z',
    deleted_at: null,
    clinical_updates_count: 5,
  },
  {
    doctor_id: 'DOC-1002',
    full_name: 'Dr. Tarek Salem',
    email: 'tarek@hospital.org',
    phone_number: '+201001112244',
    is_admin: false,
    status: 'active',
    has_password: true,
    has_google: false,
    approved_at: '2026-09-01T08:00:00Z',
    last_login_at: '2026-12-16T08:00:00Z',
    created_at: '2026-09-01T07:00:00Z',
    updated_at: '2026-12-16T08:00:00Z',
    deleted_at: null,
    clinical_updates_count: 3,
  },
];

function setupAuth(user: Doctor) {
  setAuthToken('shifts-test-token');
  server.use(
    http.get('/api/v1/auth/me', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: { doctor: user },
      }),
    ),
    http.get('/api/v1/updates/recent', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: [],
        meta: { per_page: 20, next_cursor: null, prev_cursor: null, has_more: false },
      }),
    ),
    http.get('/api/v1/doctors/directory', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: [],
      }),
    ),
  );
}

describe('Admin Shift Calendar — Phase 1', () => {
  it('hides Shift Calendar navigation link and blocks /admin/shifts for non-admin doctors', async () => {
    setupAuth(nonAdminUser);

    renderApp(undefined, { initialEntries: ['/admin/shifts'] });

    await waitFor(() => {
      expect(screen.queryByText(en.admin.shifts.title)).not.toBeInTheDocument();
    });

    expect(screen.queryByRole('link', { name: en.nav.adminShifts })).not.toBeInTheDocument();
  });

  it('renders month/week views, coverage gaps, doctor filter, and creates, edits, handles overlap, and deletes shifts', async () => {
    const user = userEvent.setup();
    setupAuth(adminUser);

    const today = getHospitalTodayIsoDate();
    let shiftsStore: DoctorShift[] = [
      {
        id: '01JFN5X0Q2M8T7R4V9W1Y3Z5AA',
        doctor_id: 'DOC-1001',
        doctor: {
          doctor_id: 'DOC-1001',
          full_name: 'Dr. Nadia Hassan',
          is_deactivated: false,
          deleted_at: null,
        },
        starts_at: `${today}T06:00:00Z`,
        ends_at: `${today}T14:00:00Z`,
        duration_minutes: 480,
        type: 'morning',
        notes: 'NICU primary',
        series_id: null,
        created_by: 'DOC-ADMIN',
        created_at: `${today}T05:00:00Z`,
        updated_at: `${today}T05:00:00Z`,
      },
    ];

    let shouldTriggerOverlap = false;

    server.use(
      http.get('/api/v1/admin/doctors', ({ request }) => {
        const url = new URL(request.url);
        const status = url.searchParams.get('status') ?? 'active';
        return HttpResponse.json({
          success: true,
          message: null,
          data: status === 'pending' ? [] : activeDoctors,
          meta: {
            current_page: 1,
            per_page: 100,
            total: status === 'pending' ? 0 : activeDoctors.length,
            last_page: 1,
          },
        });
      }),
      http.get('/api/v1/admin/shifts', ({ request }) => {
        const url = new URL(request.url);
        const doctorFilter = url.searchParams.get('doctor_id');
        const filtered = doctorFilter
          ? shiftsStore.filter((s) => s.doctor_id === doctorFilter)
          : shiftsStore;

        return HttpResponse.json({
          success: true,
          message: null,
          data: {
            shifts: filtered,
            coverage_gaps: [
              {
                starts_at: `${today}T14:00:00Z`,
                ends_at: `${today}T22:00:00Z`,
                duration_minutes: 480,
              },
            ],
            range: {
              from: `${today}T00:00:00Z`,
              to: `${today}T23:59:59Z`,
              timezone: 'Africa/Cairo',
            },
            presets: {
              morning: { start: '08:00', end: '16:00' },
              evening: { start: '16:00', end: '00:00' },
              night: { start: '00:00', end: '08:00' },
            },
          },
        });
      }),
      http.post('/api/v1/admin/shifts', async ({ request }) => {
        const body = (await request.json()) as {
          doctor_id: string;
          type: DoctorShift['type'];
          date?: string;
          notes?: string | null;
        };

        if (shouldTriggerOverlap) {
          return HttpResponse.json(
            {
              success: false,
              message: 'This shift overlaps with an existing shift for the selected doctor.',
              error: { code: 'shift_overlap' },
              meta: {
                conflicts: [
                  {
                    id: '01JFN5X0Q2M8T7R4V9W1Y3Z5AA',
                    doctor_id: body.doctor_id,
                    starts_at: `${today}T06:00:00Z`,
                    ends_at: `${today}T14:00:00Z`,
                    type: 'morning',
                  },
                ],
              },
            },
            { status: 409 },
          );
        }

        const doc = activeDoctors.find((d) => d.doctor_id === body.doctor_id);
        const created: DoctorShift = {
          id: '01JFN5X0Q2M8T7R4V9W1Y3Z5BB',
          doctor_id: body.doctor_id,
          doctor: {
            doctor_id: body.doctor_id,
            full_name: doc?.full_name ?? body.doctor_id,
            is_deactivated: false,
            deleted_at: null,
          },
          starts_at: `${today}T14:00:00Z`,
          ends_at: `${today}T22:00:00Z`,
          duration_minutes: 480,
          type: body.type,
          notes: body.notes ?? null,
          series_id: null,
          created_by: 'DOC-ADMIN',
          created_at: `${today}T05:00:00Z`,
          updated_at: `${today}T05:00:00Z`,
        };
        shiftsStore = [...shiftsStore, created];

        return HttpResponse.json(
          {
            success: true,
            message: 'Shift created successfully.',
            data: { shift: created },
          },
          { status: 201 },
        );
      }),
      http.patch('/api/v1/admin/shifts/:shiftId', async ({ params, request }) => {
        const body = (await request.json()) as { notes?: string | null };
        shiftsStore = shiftsStore.map((s) =>
          s.id === params.shiftId ? { ...s, notes: body.notes ?? null } : s,
        );
        const updated = shiftsStore.find((s) => s.id === params.shiftId)!;
        return HttpResponse.json({
          success: true,
          message: 'Shift updated successfully.',
          data: { shift: updated },
        });
      }),
      http.delete('/api/v1/admin/shifts/:shiftId', ({ params }) => {
        shiftsStore = shiftsStore.filter((s) => s.id !== params.shiftId);
        return HttpResponse.json({
          success: true,
          message: 'Shift deleted successfully.',
          data: null,
        });
      }),
    );

    renderApp(undefined, { initialEntries: ['/admin/shifts'] });

    // Page title, nav link, initial shift, and coverage gap banner appear
    expect(await screen.findByText(en.admin.shifts.title)).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: en.nav.adminShifts }).length).toBeGreaterThan(0);
    expect(
      await screen.findByTestId('shift-pill-01JFN5X0Q2M8T7R4V9W1Y3Z5AA'),
    ).toBeInTheDocument();
    expect(screen.getByTestId(`day-gap-badge-${today}`)).toBeInTheDocument();

    // Expand coverage gaps panel
    await user.click(screen.getByTestId('coverage-gaps-toggle'));
    expect(screen.getByTestId('coverage-gaps-panel')).toBeInTheDocument();

    // Switch to Week view and see shift card + coverage gap card
    await user.click(screen.getByRole('button', { name: en.admin.shifts.weekView }));
    expect(await screen.findByTestId('week-view-grid')).toBeInTheDocument();
    expect(
      screen.getByTestId('week-shift-card-01JFN5X0Q2M8T7R4V9W1Y3Z5AA'),
    ).toBeInTheDocument();
    expect(screen.getByTestId(`week-day-gap-${today}`)).toBeInTheDocument();

    // Filter by DOC-1002 -> shows empty state
    await user.selectOptions(
      screen.getByLabelText(en.admin.shifts.doctorFilterLabel),
      'DOC-1002',
    );
    expect(await screen.findByText(en.admin.shifts.emptyTitle)).toBeInTheDocument();

    // Clear filter back to All doctors
    await user.selectOptions(
      screen.getByLabelText(en.admin.shifts.doctorFilterLabel),
      '',
    );
    expect(
      await screen.findByTestId('week-shift-card-01JFN5X0Q2M8T7R4V9W1Y3Z5AA'),
    ).toBeInTheDocument();

    // Open Add Shift modal and trigger overlap conflict (409)
    shouldTriggerOverlap = true;
    await user.click(screen.getAllByRole('button', { name: en.admin.shifts.addShift })[0]!);
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: en.admin.shifts.saveCreate }));
    expect(await within(dialog).findByText(en.admin.shifts.overlapTitle)).toBeInTheDocument();

    // Switch to evening + DOC-1002 and create successfully
    shouldTriggerOverlap = false;
    await user.selectOptions(within(dialog).getByLabelText(/Doctor/i), 'DOC-1002');
    await user.click(within(dialog).getByRole('radio', { name: /Evening/i }));
    await user.click(within(dialog).getByRole('button', { name: en.admin.shifts.saveCreate }));

    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
    expect(
      await screen.findByTestId('week-shift-card-01JFN5X0Q2M8T7R4V9W1Y3Z5BB'),
    ).toBeInTheDocument();

    // Click created shift to edit & delete
    await user.click(screen.getByTestId('week-shift-card-01JFN5X0Q2M8T7R4V9W1Y3Z5BB'));
    const editDialog = await screen.findByRole('dialog');
    await user.click(
      within(editDialog).getByRole('button', { name: en.admin.shifts.deleteButton }),
    );
    await user.click(
      within(editDialog).getByRole('button', { name: en.admin.shifts.deleteConfirmYes }),
    );

    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      expect(
        screen.queryByTestId('week-shift-card-01JFN5X0Q2M8T7R4V9W1Y3Z5BB'),
      ).not.toBeInTheDocument();
    });
  });
});
