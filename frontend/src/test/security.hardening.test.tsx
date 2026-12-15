import { http, HttpResponse } from 'msw';
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import type { Doctor } from '@/api/types';
import { en } from '@/i18n/en';
import { getAuthToken, setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const mockDoctor: Doctor = {
  doctor_id: 'DOC-SEC-01',
  full_name: 'Dr. Huda Salem',
  email: 'huda@hospital.org',
  phone_number: '+201009998888',
  is_admin: false,
  is_approved: true,
  is_google_linked: false,
  has_password: true,
  approved_at: '2026-10-01T08:00:00Z',
  last_login_at: '2026-12-15T09:00:00Z',
  created_at: '2026-10-01T07:00:00Z',
  updated_at: '2026-12-15T09:00:00Z',
};

describe('Security hardening — idle lock & logout-all resilience', () => {
  it('shows local-only warning notice when logout-all cannot reach the server', async () => {
    setAuthToken('active-session-token');

    server.use(
      http.get('/api/v1/auth/me', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { doctor: mockDoctor },
        }),
      ),
      http.post('/api/v1/auth/logout-all', () => HttpResponse.error()),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/profile'] });

    const logoutAllBtn = await screen.findByRole('button', {
      name: en.profile.logoutAll,
    });
    await user.click(logoutAllBtn);

    const confirmBtn = await screen.findByRole('button', {
      name: en.profile.logoutAllConfirmAction,
    });
    await user.click(confirmBtn);

    await waitFor(() => {
      expect(screen.getByText(en.session.signedOutAllLocalOnly)).toBeInTheDocument();
    });

    expect(getAuthToken()).toBeNull();
  });

  it('invokes server logout with Bearer token when 30-minute idle lock triggers', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      setAuthToken('idle-lock-token');
      let capturedAuthHeader: string | null = null;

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
        http.post('/api/v1/auth/logout', ({ request }) => {
          capturedAuthHeader = request.headers.get('authorization');
          return HttpResponse.json({
            success: true,
            message: 'Logged out successfully.',
            data: null,
          });
        }),
      );

      renderApp(undefined, { initialEntries: ['/activity'] });

      await waitFor(() => {
        expect(
          screen.getByRole('heading', { name: en.activity.title }),
        ).toBeInTheDocument();
      });

      await act(async () => {
        await vi.advanceTimersByTimeAsync(30 * 60 * 1000 + 500);
      });

      await waitFor(() => {
        expect(screen.getByText(en.session.idleLocked)).toBeInTheDocument();
      });

      expect(getAuthToken()).toBeNull();
      expect(capturedAuthHeader).toBe('Bearer idle-lock-token');
    } finally {
      vi.useRealTimers();
    }
  });
});
