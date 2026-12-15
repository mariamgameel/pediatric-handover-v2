import { http, HttpResponse } from 'msw';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type { Doctor } from '@/api/types';
import { en } from '@/i18n/en';
import { getAuthToken, setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const mockDoctor: Doctor = {
  doctor_id: 'DOC-1001',
  full_name: 'Dr. Salma Adel',
  email: 'salma@hospital.org',
  phone_number: '+201001234567',
  is_admin: false,
  is_approved: true,
  is_google_linked: false,
  has_password: true,
  approved_at: '2026-10-01T08:00:00Z',
  last_login_at: '2026-12-15T09:00:00Z',
  created_at: '2026-10-01T07:00:00Z',
  updated_at: '2026-12-15T09:00:00Z',
};

const mockAdminDoctor: Doctor = {
  ...mockDoctor,
  doctor_id: 'DOC-ADMIN',
  full_name: 'Dr. Omar Karim',
  email: 'admin@hospital.org',
  is_admin: true,
};

describe('Phase 1 — Auth, Session & Route Guards', () => {
  it('signs in an approved doctor, stores token in sessionStorage only, and navigates to recent activity', async () => {
    server.use(
      http.post('/api/v1/auth/login', () =>
        HttpResponse.json({
          success: true,
          message: 'Logged in successfully.',
          data: {
            token: 'sanctum-test-token',
            token_type: 'Bearer',
            doctor: mockDoctor,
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
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/login'] });

    const emailInput = await screen.findByLabelText(/hospital email/i);
    // Google button must be hidden when VITE_GOOGLE_CLIENT_ID is empty
    expect(screen.queryByText(en.auth.login.orDivider)).not.toBeInTheDocument();

    await user.type(emailInput, 'salma@hospital.org');
    await user.type(screen.getByLabelText(/^password/i), 'SecretPass123');
    await user.click(screen.getByRole('button', { name: en.auth.login.submit }));

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.activity.title }),
      ).toBeInTheDocument();
    });

    expect(getAuthToken()).toBe('sanctum-test-token');
    expect(window.localStorage.getItem('pedi_handover_auth_token')).toBeNull();
  });

  it('redirects pending accounts (403 account_pending_approval) to the pending approval screen', async () => {
    server.use(
      http.post('/api/v1/auth/login', () =>
        HttpResponse.json(
          {
            success: false,
            message: 'Your doctor account is pending administrator approval.',
            error: { code: 'account_pending_approval' },
          },
          { status: 403 },
        ),
      ),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/login'] });

    await user.type(
      await screen.findByLabelText(/hospital email/i),
      'pending@hospital.org',
    );
    await user.type(screen.getByLabelText(/^password/i), 'SecretPass123');
    await user.click(screen.getByRole('button', { name: en.auth.login.submit }));

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.auth.pendingApproval.title }),
      ).toBeInTheDocument();
    });
    expect(getAuthToken()).toBeNull();
  });

  it('handles 429 too_many_requests using Retry-After and disables submit during cooldown', async () => {
    server.use(
      http.post('/api/v1/auth/login', () =>
        HttpResponse.json(
          {
            success: false,
            message: 'Too many requests.',
            error: { code: 'too_many_requests' },
          },
          {
            status: 429,
            headers: { 'Retry-After': '45' },
          },
        ),
      ),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/login'] });

    await user.type(
      await screen.findByLabelText(/hospital email/i),
      'salma@hospital.org',
    );
    await user.type(screen.getByLabelText(/^password/i), 'WrongPass123');
    await user.click(screen.getByRole('button', { name: en.auth.login.submit }));

    await waitFor(() => {
      expect(screen.getByText(/you can try again in 45s/i)).toBeInTheDocument();
    });

    expect(
      screen.getByRole('button', { name: en.auth.login.submit }),
    ).toBeDisabled();
  });

  it('registers a doctor (202) without auto-login and shows pending approval screen', async () => {
    server.use(
      http.post('/api/v1/auth/register', () =>
        HttpResponse.json(
          {
            success: true,
            message: 'Registration submitted and pending administrator approval.',
            data: {
              doctor: {
                ...mockDoctor,
                doctor_id: 'DOC-2025',
                email: 'newdoc@hospital.org',
                is_approved: false,
                approved_at: null,
              },
            },
          },
          { status: 202 },
        ),
      ),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/register'] });

    await user.type(
      await screen.findByLabelText(/hospital doctor id/i),
      'DOC-2025',
    );
    await user.type(screen.getByLabelText(/full name/i), 'Dr. New Doctor');
    await user.type(screen.getByLabelText(/hospital email/i), 'newdoc@hospital.org');
    await user.type(screen.getByLabelText(/^password/i), 'StrongPass123');
    await user.type(screen.getByLabelText(/confirm password/i), 'StrongPass123');
    await user.click(
      screen.getByRole('button', { name: en.auth.register.submit }),
    );

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.auth.pendingApproval.title }),
      ).toBeInTheDocument();
    });
    expect(getAuthToken()).toBeNull();
  });

  it('clears session and redirects to login with expired message on 401 unauthenticated during bootstrap', async () => {
    setAuthToken('expired-token');

    server.use(
      http.get('/api/v1/auth/me', () =>
        HttpResponse.json(
          {
            success: false,
            message: 'Unauthenticated.',
            error: { code: 'unauthenticated' },
          },
          { status: 401 },
        ),
      ),
    );

    renderApp(undefined, { initialEntries: ['/patients'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.auth.login.title }),
      ).toBeInTheDocument();
    });

    expect(screen.getByText(en.session.expired)).toBeInTheDocument();
    expect(getAuthToken()).toBeNull();
  });

  it('blocks non-admin doctors from admin routes and hides admin navigation', async () => {
    setAuthToken('doctor-token');

    server.use(
      http.get('/api/v1/auth/me', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { doctor: mockDoctor },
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
    );

    renderApp(undefined, { initialEntries: ['/admin/doctors'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.activity.title }),
      ).toBeInTheDocument();
    });

    expect(screen.queryByText(en.nav.adminSection)).not.toBeInTheDocument();
  });

  it('allows admin doctors into admin routes and shows admin navigation', async () => {
    setAuthToken('admin-token');

    server.use(
      http.get('/api/v1/auth/me', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { doctor: mockAdminDoctor },
        }),
      ),
      http.get('/api/v1/admin/doctors', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [],
          meta: { current_page: 1, per_page: 20, total: 0, last_page: 1 },
        }),
      ),
    );

    renderApp(undefined, { initialEntries: ['/admin/doctors'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.admin.doctors.title }),
      ).toBeInTheDocument();
    });

    expect(screen.getByText(en.nav.adminSection)).toBeInTheDocument();
  });
});
