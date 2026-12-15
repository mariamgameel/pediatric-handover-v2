import { http, HttpResponse } from 'msw';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { ClinicalUpdate, Doctor, Patient } from '@/api/types';
import { ErrorBoundary } from '@/components/ErrorBoundary';
import { en } from '@/i18n/en';
import { getAuthToken, setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const journeyDoctor: Doctor = {
  doctor_id: 'DOC-E2E-1',
  full_name: 'Dr. Layla Nabil',
  email: 'layla@hospital.org',
  phone_number: '+201001231234',
  is_admin: false,
  is_approved: true,
  is_google_linked: false,
  has_password: true,
  approved_at: '2026-10-01T08:00:00Z',
  last_login_at: '2026-12-15T08:00:00Z',
  created_at: '2026-10-01T07:00:00Z',
  updated_at: '2026-12-15T08:00:00Z',
};

const journeyPatient: Patient = {
  patient_id: 'PAT-E2E-1',
  full_name: 'Baby Adam Kareem',
  date_of_birth: '2026-12-01',
  gender: 'male',
  created_at: '2026-12-01T10:00:00Z',
  updated_at: '2026-12-01T10:00:00Z',
};

describe('Phase 5 — End-to-End Journey, Idle Lock, Error Boundary & 404', () => {
  afterEach(() => {
    vi.useRealTimers();
  });

  it('completes the full doctor handover journey: login → open patient → add update → correct it → logout', async () => {
    const timeline: ClinicalUpdate[] = [];
    let postCount = 0;

    server.use(
      http.post('/api/v1/auth/login', () =>
        HttpResponse.json({
          success: true,
          message: 'Logged in successfully.',
          data: {
            token: 'e2e-session-token',
            token_type: 'Bearer',
            doctor: journeyDoctor,
          },
        }),
      ),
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
      http.get('/api/v1/patients', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [journeyPatient],
          meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
        }),
      ),
      http.get('/api/v1/patients/PAT-E2E-1', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: journeyPatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-E2E-1/updates', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: timeline,
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
          },
        }),
      ),
      http.post('/api/v1/patients/PAT-E2E-1/updates', async ({ request }) => {
        postCount += 1;
        const body = (await request.json()) as {
          content: string;
          corrects_update_id?: string;
        };
        const created: ClinicalUpdate = {
          update_id:
            postCount === 1
              ? '01ARZ3NDEKTSV4RRFFQ69G5E21'
              : '01ARZ3NDEKTSV4RRFFQ69G5E22',
          patient_id: 'PAT-E2E-1',
          content: body.content,
          author: {
            doctor_id: journeyDoctor.doctor_id,
            full_name: journeyDoctor.full_name,
            is_deactivated: false,
          },
          corrects_update_id: body.corrects_update_id ?? null,
          created_at: '2026-12-15T10:15:00Z',
          corrections_count: 0,
        };
        timeline.unshift(created);
        return HttpResponse.json(
          {
            success: true,
            message: 'Clinical update created successfully.',
            data: { update: created },
          },
          { status: 201 },
        );
      }),
      http.post('/api/v1/auth/logout', () =>
        HttpResponse.json({
          success: true,
          message: 'Logged out successfully.',
          data: null,
        }),
      ),
    );

    const user = userEvent.setup();
    const { queryClient } = renderApp(undefined, { initialEntries: ['/login'] });

    // 1. Login -> lands on Recent activity, then navigate to Patients
    await user.type(
      await screen.findByLabelText(/hospital email/i),
      'layla@hospital.org',
    );
    await user.type(screen.getByLabelText(/^password/i), 'StrongPass123');
    await user.click(screen.getByRole('button', { name: en.auth.login.submit }));

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.activity.title }),
      ).toBeInTheDocument();
    });
    expect(getAuthToken()).toBe('e2e-session-token');

    await user.click(screen.getByRole('link', { name: en.nav.patients }));
    await waitFor(() => {
      expect(screen.getByText('Baby Adam Kareem')).toBeInTheDocument();
    });

    // 2. Open patient detail
    await user.click(screen.getByText('Baby Adam Kareem'));
    const composer = await screen.findByLabelText(en.updates.contentLabel);
    expect(
      screen.getByRole('heading', { name: 'Baby Adam Kareem' }),
    ).toBeInTheDocument();

    // 3. Add a clinical update
    await user.type(composer, 'Feeding well, bilirubin 8.5 mg/dL.');
    await user.click(
      screen.getByRole('button', { name: en.updates.submitUpdate }),
    );

    await waitFor(() => {
      expect(
        screen.getByText('Feeding well, bilirubin 8.5 mg/dL.'),
      ).toBeInTheDocument();
    });

    // 4. Correct the update
    const originalCard = document.getElementById(
      'update-01ARZ3NDEKTSV4RRFFQ69G5E21',
    )!;
    await user.click(
      within(originalCard).getByRole('button', {
        name: en.updates.correctThisUpdate,
      }),
    );

    await user.type(composer, 'Correction: bilirubin was 8.2 mg/dL.');
    await user.click(
      screen.getByRole('button', { name: en.updates.submitCorrection }),
    );

    await waitFor(() => {
      expect(
        screen.getByText('Correction: bilirubin was 8.2 mg/dL.'),
      ).toBeInTheDocument();
    });
    expect(
      within(originalCard).getByRole('button', { name: /corrected \(1\)/i }),
    ).toBeInTheDocument();

    // 5. Logout -> clears sessionStorage token and query cache, redirects to login
    await user.click(screen.getByRole('button', { name: en.nav.signOut }));

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.auth.login.title }),
      ).toBeInTheDocument();
    });

    expect(getAuthToken()).toBeNull();
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0);
    expect(screen.getByText(en.session.signedOut)).toBeInTheDocument();
  });

  it('locks the session after 30 minutes of inactivity, clearing token and cache', async () => {
    setAuthToken('idle-test-token');

    server.use(
      http.get('/api/v1/auth/me', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { doctor: journeyDoctor },
        }),
      ),
      http.get('/api/v1/patients', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [journeyPatient],
          meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
        }),
      ),
      http.post('/api/v1/auth/logout', () =>
        HttpResponse.json({
          success: true,
          message: 'Logged out successfully.',
          data: null,
        }),
      ),
    );

    vi.useFakeTimers({ shouldAdvanceTime: true });

    const { queryClient } = renderApp(undefined, {
      initialEntries: ['/patients'],
    });

    await waitFor(() => {
      expect(screen.getByText('Baby Adam Kareem')).toBeInTheDocument();
    });

    // Advance clock past 30 minutes of inactivity
    await act(async () => {
      vi.advanceTimersByTime(30 * 60 * 1000 + 500);
    });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.auth.login.title }),
      ).toBeInTheDocument();
    });

    expect(getAuthToken()).toBeNull();
    expect(queryClient.getQueryCache().getAll()).toHaveLength(0);
    expect(screen.getByText(en.session.idleLocked)).toBeInTheDocument();
  });

  it('renders ErrorBoundary fallback without leaking raw error messages', () => {
    const consoleErrorSpy = vi
      .spyOn(console, 'error')
      .mockImplementation(() => {});

    function CrashingComponent(): never {
      throw new Error('SENSITIVE_PATIENT_SECRET_DATA');
    }

    render(
      <ErrorBoundary>
        <CrashingComponent />
      </ErrorBoundary>,
    );

    expect(
      screen.getByRole('heading', { name: en.errorBoundary.title }),
    ).toBeInTheDocument();
    expect(
      screen.queryByText(/SENSITIVE_PATIENT_SECRET_DATA/i),
    ).not.toBeInTheDocument();

    consoleErrorSpy.mockRestore();
  });

  it('renders the global 404 page for unknown routes', async () => {
    renderApp(undefined, { initialEntries: ['/does-not-exist'] });

    expect(
      await screen.findByRole('heading', { name: en.app.notFoundTitle }),
    ).toBeInTheDocument();
  });
});
