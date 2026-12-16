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
      http.get('/api/v1/admin/shifts/on-now', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: {
            as_of: `${today}T10:00:00Z`,
            timezone: 'Africa/Cairo',
            on_now: shiftsStore.slice(0, 1),
            count: Math.min(1, shiftsStore.length),
          },
        }),
      ),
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
          data: { deleted_count: 1, kept_started_count: 0, scope: 'single' },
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

  it('supports Phase 2 tools: Who is on now panel (populated & empty), Repeat/Copy-Week conflict blocking + skipped-inactive notice, Swap conflict handling, and Delete This & Following kept-started feedback', async () => {
    const user = userEvent.setup();
    setupAuth(adminUser);

    const today = getHospitalTodayIsoDate();
    const seriesId = '01JFN5X0Q2M8T7R4V9W1SERIES';
    let deletedScopeReceived: string | null = null;
    let repeatConflictMode = true;
    let copyConflictMode = true;
    let swapConflictMode = true;
    let onNowEmptyMode = false;

    let shiftsStore: DoctorShift[] = [
      {
        id: '01JFN5X0Q2M8T7R4V9W1Y3Z5S1',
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
        notes: 'Series shift',
        series_id: seriesId,
        created_by: 'DOC-ADMIN',
        created_at: `${today}T05:00:00Z`,
        updated_at: `${today}T05:00:00Z`,
      },
      {
        id: '01JFN5X0Q2M8T7R4V9W1Y3Z5S2',
        doctor_id: 'DOC-1002',
        doctor: {
          doctor_id: 'DOC-1002',
          full_name: 'Dr. Tarek Salem',
          is_deactivated: false,
          deleted_at: null,
        },
        starts_at: `${today}T14:00:00Z`,
        ends_at: `${today}T22:00:00Z`,
        duration_minutes: 480,
        type: 'evening',
        notes: null,
        series_id: null,
        created_by: 'DOC-ADMIN',
        created_at: `${today}T05:00:00Z`,
        updated_at: `${today}T05:00:00Z`,
      },
    ];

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
      http.get('/api/v1/admin/shifts/on-now', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: {
            as_of: `${today}T10:00:00Z`,
            timezone: 'Africa/Cairo',
            on_now: onNowEmptyMode ? [] : [shiftsStore[0]!],
            count: onNowEmptyMode ? 0 : 1,
          },
        }),
      ),
      http.get('/api/v1/admin/shifts', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: {
            shifts: shiftsStore,
            coverage_gaps: [],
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
        }),
      ),
      http.post('/api/v1/admin/shifts/repeat', async ({ request }) => {
        const body = (await request.json()) as { dry_run?: boolean };
        if (body.dry_run) {
          return HttpResponse.json({
            success: true,
            message: null,
            data: {
              dry_run: true,
              occurrences_count: 4,
              candidates: [],
              conflicts: repeatConflictMode
                ? [
                    {
                      id: '01JFN5X0Q2M8T7R4V9W1Y3Z5S1',
                      doctor_id: 'DOC-1001',
                      date: today,
                      starts_at: `${today}T06:00:00Z`,
                      ends_at: `${today}T14:00:00Z`,
                      type: 'morning',
                    },
                  ]
                : [],
            },
          });
        }

        return HttpResponse.json(
          {
            success: true,
            message: 'Repeating shifts created successfully.',
            data: {
              dry_run: false,
              series_id: '01NEW_SERIES',
              occurrences_count: 4,
              shifts: [],
            },
          },
          { status: 201 },
        );
      }),
      http.post('/api/v1/admin/shifts/copy-week', async ({ request }) => {
        const body = (await request.json()) as { dry_run?: boolean };
        if (body.dry_run) {
          return HttpResponse.json({
            success: true,
            message: null,
            data: {
              dry_run: true,
              source_week_start: '2026-12-14',
              target_week_start: '2026-12-21',
              copied_count: 2,
              skipped_inactive_count: 2,
              candidates: [],
              conflicts: copyConflictMode
                ? [
                    {
                      id: '01JFN5X0Q2M8T7R4V9W1Y3Z5S2',
                      doctor_id: 'DOC-1002',
                      doctor_name: 'Dr. Tarek Salem',
                      date: '2026-12-21',
                      starts_at: '2026-12-21T14:00:00Z',
                      ends_at: '2026-12-21T22:00:00Z',
                      type: 'evening',
                    },
                  ]
                : [],
            },
          });
        }
        return HttpResponse.json(
          {
            success: true,
            message: 'Week copied successfully.',
            data: {
              dry_run: false,
              source_week_start: '2026-12-14',
              target_week_start: '2026-12-21',
              copied_count: 2,
              skipped_inactive_count: 2,
              shifts: [],
            },
          },
          { status: 201 },
        );
      }),
      http.post('/api/v1/admin/shifts/swap', () => {
        if (swapConflictMode) {
          return HttpResponse.json(
            {
              success: false,
              message: 'Cannot swap shifts because the swap would create an overlapping shift.',
              error: { code: 'shift_overlap' },
              meta: {
                conflicts: [
                  {
                    id: '01CONFLICT',
                    doctor_id: 'DOC-1002',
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
        shiftsStore = [
          { ...shiftsStore[0]!, doctor_id: 'DOC-1002', doctor: shiftsStore[1]!.doctor },
          { ...shiftsStore[1]!, doctor_id: 'DOC-1001', doctor: shiftsStore[0]!.doctor },
        ];
        return HttpResponse.json({
          success: true,
          message: 'Shifts swapped successfully.',
          data: { shifts: shiftsStore },
        });
      }),
      http.delete('/api/v1/admin/shifts/:shiftId', ({ request, params }) => {
        const url = new URL(request.url);
        deletedScopeReceived = url.searchParams.get('scope') ?? 'single';
        shiftsStore = shiftsStore.filter((s) => s.id !== params.shiftId);
        return HttpResponse.json({
          success: true,
          message: 'Deleted 2 upcoming shift(s); 1 already-started shift(s) were kept as history.',
          data: {
            deleted_count: 2,
            kept_started_count: 1,
            scope: deletedScopeReceived,
          },
        });
      }),
    );

    renderApp(undefined, { initialEntries: ['/admin/shifts'] });

    // 1. "Who is on now" panel shows currently on-duty doctor, then empty state on refresh
    const onNowPanel = await screen.findByTestId('on-now-panel');
    expect(within(onNowPanel).getByText(en.admin.shifts.onNowTitle)).toBeInTheDocument();
    expect(
      await within(onNowPanel).findByTestId('on-now-shift-01JFN5X0Q2M8T7R4V9W1Y3Z5S1'),
    ).toBeInTheDocument();

    onNowEmptyMode = true;
    await user.click(within(onNowPanel).getByRole('button', { name: en.admin.shifts.onNowRefresh }));
    expect(await within(onNowPanel).findByText(en.admin.shifts.onNowEmpty)).toBeInTheDocument();

    // 2. Repeat Weekly modal: dry-run conflicts block save -> clearing conflicts allows commit
    await user.click(screen.getByRole('button', { name: en.admin.shifts.repeatButton }));
    const repeatDialog = await screen.findByRole('dialog');
    await user.click(
      within(repeatDialog).getByRole('button', { name: en.admin.shifts.previewConflicts }),
    );
    expect(await within(repeatDialog).findByTestId('repeat-preview-result')).toHaveTextContent(
      /1 conflict/i,
    );
    expect(
      within(repeatDialog).queryByRole('button', { name: /Create 4 shift/i }),
    ).not.toBeInTheDocument();

    repeatConflictMode = false;
    await user.click(
      within(repeatDialog).getByRole('button', { name: en.admin.shifts.previewConflicts }),
    );
    const confirmRepeatBtn = await within(repeatDialog).findByRole('button', {
      name: /Create 4 shift/i,
    });
    await user.click(confirmRepeatBtn);
    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    // 3. Copy Week modal: dry-run conflicts block save AND clearly show skipped_inactive_count notice
    await user.click(screen.getByRole('button', { name: en.admin.shifts.copyWeekButton }));
    const copyDialog = await screen.findByRole('dialog');
    await user.click(
      within(copyDialog).getByRole('button', { name: en.admin.shifts.previewConflicts }),
    );
    expect(await within(copyDialog).findByTestId('copy-week-preview-result')).toHaveTextContent(
      /1 conflict/i,
    );
    expect(within(copyDialog).getByTestId('copy-skipped-inactive-notice')).toHaveTextContent(
      /2 shift\(s\) from deactivated\/pending doctors will be skipped/i,
    );
    expect(
      within(copyDialog).queryByRole('button', { name: /Copy 2 shift/i }),
    ).not.toBeInTheDocument();

    copyConflictMode = false;
    await user.click(
      within(copyDialog).getByRole('button', { name: en.admin.shifts.previewConflicts }),
    );
    const confirmCopyBtn = await within(copyDialog).findByRole('button', {
      name: /Copy 2 shift/i,
    });
    await user.click(confirmCopyBtn);
    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    // 4. Swap Shifts modal: shows conflict alert on 409, then succeeds when resolved
    await user.click(screen.getByRole('button', { name: en.admin.shifts.swapButton }));
    const swapDialog = await screen.findByRole('dialog');
    await user.click(
      within(swapDialog).getByRole('button', { name: en.admin.shifts.confirmSwap }),
    );
    expect(await within(swapDialog).findByText(en.admin.shifts.overlapTitle)).toBeInTheDocument();

    swapConflictMode = false;
    await user.click(
      within(swapDialog).getByRole('button', { name: en.admin.shifts.confirmSwap }),
    );
    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    // 5. Series shift delete passes scope=following and informs admin how many started shifts were kept
    await user.click(screen.getByTestId('shift-pill-01JFN5X0Q2M8T7R4V9W1Y3Z5S1'));
    const editDialog = await screen.findByRole('dialog');
    await user.click(
      within(editDialog).getByRole('button', { name: en.admin.shifts.deleteButton }),
    );
    await user.click(
      within(editDialog).getByRole('button', {
        name: en.admin.shifts.deleteThisAndFollowing,
      }),
    );

    await waitFor(() => {
      expect(deletedScopeReceived).toBe('following');
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
    expect(
      await screen.findByText(/1 already-started shift\(s\) were kept as history/i),
    ).toBeInTheDocument();
  });

  it('renders Phase 3 Monthly Scheduled Hours report tab (including deactivated doctors) and exports CSV', async () => {
    const user = userEvent.setup();
    setupAuth(adminUser);

    const today = getHospitalTodayIsoDate();
    const currentMonth = today.slice(0, 7);
    let csvRequestedMonth: string | null = null;

    server.use(
      http.get('/api/v1/admin/doctors', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: activeDoctors,
          meta: { current_page: 1, per_page: 100, total: 2, last_page: 1 },
        }),
      ),
      http.get('/api/v1/admin/shifts/on-now', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { as_of: `${today}T10:00:00Z`, timezone: 'Africa/Cairo', on_now: [], count: 0 },
        }),
      ),
      http.get('/api/v1/admin/shifts', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: {
            shifts: [],
            coverage_gaps: [],
            range: { from: `${today}T00:00:00Z`, to: `${today}T23:59:59Z`, timezone: 'Africa/Cairo' },
            presets: {
              morning: { start: '08:00', end: '16:00' },
              evening: { start: '16:00', end: '00:00' },
              night: { start: '00:00', end: '08:00' },
            },
          },
        }),
      ),
      http.get('/api/v1/admin/shifts/reports/monthly', ({ request }) => {
        const url = new URL(request.url);
        const month = url.searchParams.get('month') ?? currentMonth;
        return HttpResponse.json({
          success: true,
          message: null,
          data: {
            month,
            timezone: 'Africa/Cairo',
            hours_basis: 'scheduled_hours_not_attendance',
            note: 'Scheduled hours based on assigned shifts (not attendance logs).',
            range: { from: `${month}-01T00:00:00Z`, to: `${month}-28T23:59:59Z` },
            totals: {
              doctors_count: 2,
              shifts_count: 3,
              scheduled_minutes: 1200,
              scheduled_hours: 20,
            },
            doctors: [
              {
                doctor_id: 'DOC-1001',
                full_name: 'Dr. Nadia Hassan',
                is_deactivated: false,
                deleted_at: null,
                shifts_count: 2,
                scheduled_minutes: 960,
                scheduled_hours: 16,
                by_type: {
                  morning: { shifts: 2, minutes: 960, hours: 16 },
                  evening: { shifts: 0, minutes: 0, hours: 0 },
                  night: { shifts: 0, minutes: 0, hours: 0 },
                  custom: { shifts: 0, minutes: 0, hours: 0 },
                },
              },
              {
                doctor_id: 'DOC-OLD-1',
                full_name: 'Dr. Former Staff',
                is_deactivated: true,
                deleted_at: `${month}-10T10:00:00Z`,
                shifts_count: 1,
                scheduled_minutes: 240,
                scheduled_hours: 4,
                by_type: {
                  morning: { shifts: 1, minutes: 240, hours: 4 },
                  evening: { shifts: 0, minutes: 0, hours: 0 },
                  night: { shifts: 0, minutes: 0, hours: 0 },
                  custom: { shifts: 0, minutes: 0, hours: 0 },
                },
              },
            ],
          },
        });
      }),
      http.get('/api/v1/admin/shifts/reports/monthly/export', ({ request }) => {
        const url = new URL(request.url);
        csvRequestedMonth = url.searchParams.get('month');
        const bodyBytes = new TextEncoder().encode(
          'month,doctor_id,doctor_name,scheduled_hours\n2026-12,DOC-1001,د. سارة أحمد,16.00\n',
        );
        const bomBytes = new Uint8Array(3 + bodyBytes.length);
        bomBytes.set([0xef, 0xbb, 0xbf], 0);
        bomBytes.set(bodyBytes, 3);
        return new HttpResponse(bomBytes, {
          status: 200,
          headers: {
            'Content-Type': 'text/csv; charset=UTF-8',
            'Content-Disposition': `attachment; filename="scheduled-hours-${csvRequestedMonth}.csv"`,
          },
        });
      }),
    );

    let downloadedBlob: Blob | null = null;
    const origCreateObjectURL = URL.createObjectURL;
    const origRevokeObjectURL = URL.revokeObjectURL;
    URL.createObjectURL = (obj: Blob | MediaSource) => {
      if (obj instanceof Blob) {
        downloadedBlob = obj;
      }
      return 'blob:mock-csv';
    };
    URL.revokeObjectURL = () => {};

    try {
      renderApp(undefined, { initialEntries: ['/admin/shifts'] });

      await user.click(await screen.findByRole('tab', { name: en.admin.shifts.reportTab }));

      const panel = await screen.findByTestId('monthly-hours-report-panel');
      expect(within(panel).getByTestId('scheduled-hours-basis-badge')).toHaveTextContent(
        /Scheduled hours — not attendance/i,
      );

      // Active and deactivated doctor rows appear with scheduled hours
      const activeRow = await within(panel).findByTestId('report-row-DOC-1001');
      expect(activeRow).toHaveTextContent('Dr. Nadia Hassan');
      expect(activeRow).toHaveTextContent('16.00 h');

      const deactivatedRow = within(panel).getByTestId('report-row-DOC-OLD-1');
      expect(deactivatedRow).toHaveTextContent('Dr. Former Staff');
      expect(deactivatedRow).toHaveTextContent(en.admin.shifts.deactivatedDoctorTag);
      expect(deactivatedRow).toHaveTextContent('4.00 h');

      // Export CSV button calls monthly export endpoint and downloaded blob preserves UTF-8 BOM + Arabic text
      await user.click(
        within(panel).getByRole('button', { name: en.admin.shifts.report.exportCsv }),
      );
      await waitFor(() => {
        expect(csvRequestedMonth).toBe(currentMonth);
        expect(downloadedBlob).not.toBeNull();
      });

      const rawBytes = await new Promise<Uint8Array>((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(new Uint8Array(reader.result as ArrayBuffer));
        reader.onerror = () => reject(reader.error ?? new Error('Failed to read blob'));
        reader.readAsArrayBuffer(downloadedBlob!);
      });
      expect(Array.from(rawBytes.slice(0, 3))).toEqual([0xef, 0xbb, 0xbf]);
      const decodedText = new TextDecoder('utf-8').decode(rawBytes);
      expect(decodedText).toContain('د. سارة أحمد');
    } finally {
      URL.createObjectURL = origCreateObjectURL;
      URL.revokeObjectURL = origRevokeObjectURL;
    }
  });

  it('omits date, type, and times from PATCH payload when editing only notes or doctor', async () => {
    const user = userEvent.setup();
    setupAuth(adminUser);

    const today = getHospitalTodayIsoDate();
    let lastPatchPayload: Record<string, unknown> | null = null;

    const existingShift: DoctorShift = {
      id: '01JFN5X0Q2M8T7R4V9W1Y3Z5ED',
      doctor_id: 'DOC-1001',
      doctor: {
        doctor_id: 'DOC-1001',
        full_name: 'Dr. Nadia Hassan',
        is_deactivated: false,
        deleted_at: null,
      },
      starts_at: `${today}T05:00:00Z`,
      ends_at: `${today}T13:00:00Z`,
      duration_minutes: 480,
      type: 'morning',
      notes: 'Old note',
      series_id: null,
      created_by: 'DOC-ADMIN',
      created_at: `${today}T04:00:00Z`,
      updated_at: `${today}T04:00:00Z`,
    };

    server.use(
      http.get('/api/v1/admin/doctors', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: activeDoctors,
          meta: { current_page: 1, per_page: 100, total: 2, last_page: 1 },
        }),
      ),
      http.get('/api/v1/admin/shifts/on-now', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { as_of: `${today}T10:00:00Z`, timezone: 'Africa/Cairo', on_now: [], count: 0 },
        }),
      ),
      http.get('/api/v1/admin/shifts', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: {
            shifts: [existingShift],
            coverage_gaps: [],
            range: { from: `${today}T00:00:00Z`, to: `${today}T23:59:59Z`, timezone: 'Africa/Cairo' },
            presets: {
              morning: { start: '08:00', end: '16:00' },
              evening: { start: '16:00', end: '00:00' },
              night: { start: '00:00', end: '08:00' },
            },
          },
        }),
      ),
      http.patch('/api/v1/admin/shifts/:shiftId', async ({ request }) => {
        lastPatchPayload = (await request.json()) as Record<string, unknown>;
        return HttpResponse.json({
          success: true,
          message: 'Shift updated successfully.',
          data: {
            shift: {
              ...existingShift,
              doctor_id: String(lastPatchPayload.doctor_id ?? existingShift.doctor_id),
              notes: (lastPatchPayload.notes as string | null) ?? null,
            },
          },
        });
      }),
    );

    renderApp(undefined, { initialEntries: ['/admin/shifts'] });

    await user.click(await screen.findByTestId(`shift-pill-${existingShift.id}`));
    const dialog = await screen.findByRole('dialog');

    // Change only doctor and notes (leave type & date untouched)
    await user.selectOptions(within(dialog).getByLabelText(/Doctor/i), 'DOC-1002');
    const notesInput = within(dialog).getByLabelText(en.admin.shifts.notesLabel);
    await user.clear(notesInput);
    await user.type(notesInput, 'Updated note only');
    await user.click(within(dialog).getByRole('button', { name: en.admin.shifts.saveEdit }));

    await waitFor(() => {
      expect(lastPatchPayload).not.toBeNull();
    });

    expect(lastPatchPayload).toEqual({
      doctor_id: 'DOC-1002',
      notes: 'Updated note only',
    });
    expect(lastPatchPayload).not.toHaveProperty('date');
    expect(lastPatchPayload).not.toHaveProperty('type');
    expect(lastPatchPayload).not.toHaveProperty('starts_at');
    expect(lastPatchPayload).not.toHaveProperty('ends_at');
    expect(lastPatchPayload).not.toHaveProperty('local_starts_at');
    expect(lastPatchPayload).not.toHaveProperty('local_ends_at');
  });
});
