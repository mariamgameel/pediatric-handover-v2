import { http, HttpResponse } from 'msw';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type { Doctor } from '@/api/types';
import { en } from '@/i18n/en';
import { getAuthToken, setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const passwordDoctor: Doctor = {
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

const googleOnlyDoctor: Doctor = {
  ...passwordDoctor,
  doctor_id: 'DOC-GOOG',
  full_name: 'Dr. Karim Google',
  email: 'karim.google@hospital.org',
  is_google_linked: true,
  has_password: false,
};

function setupDoctor(doctor: Doctor) {
  setAuthToken('phase3-token');
  server.use(
    http.get('/api/v1/auth/me', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: { doctor },
      }),
    ),
  );
}

describe('Phase 3 — Profile', () => {
  it('locks email field when Google-linked and hides change password form when has_password is false', async () => {
    setupDoctor(googleOnlyDoctor);

    let receivedPatchBody: Record<string, unknown> | null = null;
    server.use(
      http.patch('/api/v1/profile', async ({ request }) => {
        receivedPatchBody = (await request.json()) as Record<string, unknown>;
        return HttpResponse.json({
          success: true,
          message: 'Profile updated successfully.',
          data: {
            doctor: {
              ...googleOnlyDoctor,
              full_name: String(receivedPatchBody.full_name ?? googleOnlyDoctor.full_name),
            },
          },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/profile'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.profile.title }),
      ).toBeInTheDocument();
    });

    const emailInput = screen.getByLabelText(/hospital email/i);
    expect(emailInput).toBeDisabled();
    expect(emailInput).toHaveAttribute('readonly');

    // Password form hidden for Google-only account
    expect(
      screen.getByText(en.profile.googleOnlyPasswordNote),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole('button', { name: en.profile.updatePassword }),
    ).not.toBeInTheDocument();

    // Save button disabled until a field changes
    const saveBtn = screen.getByRole('button', { name: en.profile.saveProfile });
    expect(saveBtn).toBeDisabled();

    // Edit full name -> PATCH sends ONLY full_name (never email)
    const nameInput = screen.getByLabelText(/full name/i);
    await user.clear(nameInput);
    await user.type(nameInput, 'Dr. Karim Updated');
    expect(saveBtn).toBeEnabled();
    await user.click(saveBtn);

    await waitFor(() => {
      expect(receivedPatchBody).toEqual({ full_name: 'Dr. Karim Updated' });
    });
  });

  it('requires current_password only when email changes on a password account and sends only changed fields', async () => {
    setupDoctor(passwordDoctor);

    const patchPayloads: Array<Record<string, unknown>> = [];
    server.use(
      http.patch('/api/v1/profile', async ({ request }) => {
        const body = (await request.json()) as Record<string, unknown>;
        patchPayloads.push(body);
        return HttpResponse.json({
          success: true,
          message: 'Profile updated successfully.',
          data: {
            doctor: {
              ...passwordDoctor,
              full_name: (body.full_name as string | undefined) ?? passwordDoctor.full_name,
              email: (body.email as string | undefined) ?? passwordDoctor.email,
            },
          },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/profile'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.profile.title }),
      ).toBeInTheDocument();
    });

    // Changing only name does NOT reveal current_password for email
    const nameInput = screen.getByLabelText(/full name/i);
    await user.clear(nameInput);
    await user.type(nameInput, 'Dr. Salma Renamed');
    expect(
      screen.queryByLabelText(/required for email change/i),
    ).not.toBeInTheDocument();

    // Changing email reveals current_password field and requires it
    const emailInput = screen.getByLabelText(/hospital email/i);
    await user.clear(emailInput);
    await user.type(emailInput, 'salma.new@hospital.org');

    const currentPasswordForEmail = screen.getByLabelText(
      /required for email change/i,
    );
    expect(currentPasswordForEmail).toBeInTheDocument();

    // Submitting without current_password triggers client validation error
    await user.click(screen.getByRole('button', { name: en.profile.saveProfile }));
    await waitFor(() => {
      expect(
        screen.getByText(en.validation.currentPasswordRequiredForEmail),
      ).toBeInTheDocument();
    });
    expect(patchPayloads).toHaveLength(0);

    // Provide current_password and submit
    await user.type(currentPasswordForEmail, 'CurrentPass123');
    await user.click(screen.getByRole('button', { name: en.profile.saveProfile }));

    await waitFor(() => {
      expect(patchPayloads).toHaveLength(1);
    });

    expect(patchPayloads[0]).toEqual({
      full_name: 'Dr. Salma Renamed',
      email: 'salma.new@hospital.org',
      current_password: 'CurrentPass123',
    });
  });

  it('changes password successfully while keeping the current session active', async () => {
    setupDoctor(passwordDoctor);

    let passwordPutCalled = false;
    server.use(
      http.put('/api/v1/profile/password', () => {
        passwordPutCalled = true;
        return HttpResponse.json({
          success: true,
          message: 'Password changed successfully.',
          data: null,
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/profile'] });

    await waitFor(() => {
      expect(
        screen.getByRole('button', { name: en.profile.updatePassword }),
      ).toBeInTheDocument();
    });

    const passwordSection = screen
      .getByRole('heading', { name: en.profile.passwordSectionTitle })
      .closest('section')!;

    await user.type(
      within(passwordSection).getByLabelText(/^current password/i),
      'OldPassword123',
    );
    await user.type(
      within(passwordSection).getByLabelText(/^new password/i),
      'NewPassword456',
    );
    await user.type(
      within(passwordSection).getByLabelText(/^confirm new password/i),
      'NewPassword456',
    );

    await user.click(
      within(passwordSection).getByRole('button', {
        name: en.profile.updatePassword,
      }),
    );

    await waitFor(() => {
      expect(passwordPutCalled).toBe(true);
    });

    // Toast informs other devices signed out, fields cleared, session STILL active!
    expect(
      screen.getByText(en.profile.passwordChangedToast),
    ).toBeInTheDocument();
    expect(getAuthToken()).toBe('phase3-token');
    expect(
      within(passwordSection).getByLabelText(/^current password/i),
    ).toHaveValue('');
  });

  it('logs out of all devices after confirmation, clearing token and redirecting to login', async () => {
    setupDoctor(passwordDoctor);

    let logoutAllCalled = false;
    server.use(
      http.post('/api/v1/auth/logout-all', () => {
        logoutAllCalled = true;
        return HttpResponse.json({
          success: true,
          message: 'Logged out from all devices.',
          data: null,
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/profile'] });

    await waitFor(() => {
      expect(
        screen.getByRole('button', { name: en.profile.logoutAll }),
      ).toBeInTheDocument();
    });

    await user.click(screen.getByRole('button', { name: en.profile.logoutAll }));

    const dialog = screen.getByRole('dialog');
    await user.click(
      within(dialog).getByRole('button', {
        name: en.profile.logoutAllConfirmAction,
      }),
    );

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: en.auth.login.title }),
      ).toBeInTheDocument();
    });

    expect(logoutAllCalled).toBe(true);
    expect(getAuthToken()).toBeNull();
    expect(screen.getByText(en.session.signedOutAll)).toBeInTheDocument();
  });
});
