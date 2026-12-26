import { http, HttpResponse } from 'msw';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type {
  Doctor,
  Patient,
  PatientClinicalProfileEvent,
} from '@/api/types';
import { ar } from '@/i18n/ar';
import { en } from '@/i18n/en';
import { setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const activeDoctor: Doctor = {
  doctor_id: 'DOC-3001',
  full_name: 'Dr. Salma Adel',
  email: 'salma@hospital.org',
  phone_number: '+201001234567',
  is_admin: false,
  is_approved: true,
  is_google_linked: false,
  has_password: true,
  approved_at: '2026-10-01T08:00:00Z',
  last_login_at: '2026-12-20T09:00:00Z',
  created_at: '2026-10-01T07:00:00Z',
  updated_at: '2026-12-20T09:00:00Z',
};

const baseClinicalPatient: Patient = {
  patient_id: 'PAT-CP-100',
  full_name: 'Baby Layla Mostafa',
  date_of_birth: '2025-06-15',
  gender: 'female',
  status: 'admitted',
  admitted_at: '2026-12-18T08:00:00Z',
  status_changed_at: null,
  transfer_destination: null,
  status_note: null,
  file_number: 'FILE-2026-042',
  bed_number: 'PICU-B4',
  main_diagnosis: 'Acute bronchiolitis',
  associated_diagnoses: ['Prematurity', 'Mild anemia'],
  allergy_status: 'has_allergies',
  allergies: ['Penicillin', 'Peanuts'],
  responsible_doctor_id: 'DOC-3001',
  responsible_doctor: {
    doctor_id: 'DOC-3001',
    full_name: 'Dr. Salma Adel',
    is_active: true,
  },
  latest_weight: {
    observation_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5W1',
    update_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5U1',
    value: 8.5,
    unit: 'kg',
    observed_at: '2026-12-20T09:30:00Z',
    source_corrected: false,
  },
  clinical_profile_last_event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5E1',
  created_at: '2026-12-18T08:00:00Z',
  updated_at: '2026-12-20T09:30:00Z',
};

function setupCommonHandlers(patientRef: { current: Patient }) {
  server.use(
    http.get('/api/v1/auth/me', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: { doctor: activeDoctor },
      }),
    ),
    http.get(`/api/v1/patients/${patientRef.current.patient_id}`, () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: { patient: patientRef.current },
      }),
    ),
    http.get(`/api/v1/patients/${patientRef.current.patient_id}/updates`, () =>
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
    http.get('/api/v1/doctors/directory', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: [
          {
            doctor_id: 'DOC-3001',
            full_name: 'Dr. Salma Adel',
            is_deactivated: false,
          },
          {
            doctor_id: 'DOC-3002',
            full_name: 'Dr. Tarek Mansour',
            is_deactivated: false,
          },
        ],
        meta: { current_page: 1, per_page: 25, total: 2, last_page: 1 },
      }),
    ),
  );
}

describe('Patient Clinical Profile — allergies, derived weight, optimistic concurrency & history', () => {
  it('1. displays clinical profile fields, prominent allergies, and latest weight with date (and no verify warning when uncorrected)', async () => {
    setAuthToken('test-doctor-token');
    setupCommonHandlers({ current: { ...baseClinicalPatient } });

    renderApp(undefined, { initialEntries: ['/patients/PAT-CP-100'] });

    expect(await screen.findByText('Baby Layla Mostafa')).toBeInTheDocument();
    expect(screen.getByText('FILE-2026-042')).toBeInTheDocument();
    expect(screen.getByText(/PICU-B4/)).toBeInTheDocument();
    expect(screen.getByText('Acute bronchiolitis')).toBeInTheDocument();
    expect(screen.getByText('Prematurity')).toBeInTheDocument();
    expect(screen.getByText('Mild anemia')).toBeInTheDocument();
    expect(screen.getAllByText('Dr. Salma Adel').length).toBeGreaterThanOrEqual(2);

    // Prominent allergies banner
    const allergyBanner = screen.getByTestId('patient-allergy-banner');
    expect(allergyBanner).toHaveAttribute('data-allergy-status', 'has_allergies');
    expect(within(allergyBanner).getByText('Penicillin')).toBeInTheDocument();
    expect(within(allergyBanner).getByText('Peanuts')).toBeInTheDocument();

    // Latest weight with date and no verify warning
    const weightCard = screen.getByTestId('patient-latest-weight-card');
    expect(within(weightCard).getByText('8.5 kg')).toBeInTheDocument();
    expect(within(weightCard).getByText(/Recorded/i)).toBeInTheDocument();
    expect(screen.queryByTestId('verify-weight-warning')).not.toBeInTheDocument();
  });

  it('2. shows "Verify this weight" when latest_weight.source_corrected is true, and empty message when latest_weight is null', async () => {
    setAuthToken('test-doctor-token');
    const patientRef: { current: Patient } = {
      current: {
        ...baseClinicalPatient,
        latest_weight: {
          observation_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5W2',
          update_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5U2',
          value: 9.2,
          unit: 'kg',
          observed_at: '2026-12-20T09:30:00Z',
          source_corrected: true,
        },
      },
    };
    setupCommonHandlers(patientRef);

    const { unmount } = renderApp(undefined, {
      initialEntries: ['/patients/PAT-CP-100'],
    });

    expect(await screen.findByText('9.2 kg')).toBeInTheDocument();
    const warning = screen.getByTestId('verify-weight-warning');
    expect(warning).toHaveTextContent(en.patients.latestWeightVerifyWarning);
    unmount();

    // When no weight observation exists
    patientRef.current = { ...baseClinicalPatient, latest_weight: null };
    setupCommonHandlers(patientRef);
    renderApp(undefined, { initialEntries: ['/patients/PAT-CP-100'] });

    expect(await screen.findByText(en.patients.latestWeightEmpty)).toBeInTheDocument();
  });

  it('3. visually distinguishes "unknown" from "none_known" allergies on both profile and patient list', async () => {
    setAuthToken('test-doctor-token');

    const unknownPatient: Patient = {
      ...baseClinicalPatient,
      patient_id: 'PAT-ALG-UNK',
      full_name: 'Baby Unknown Allergy',
      allergy_status: 'unknown',
      allergies: [],
    };
    const noneKnownPatient: Patient = {
      ...baseClinicalPatient,
      patient_id: 'PAT-ALG-NKA',
      full_name: 'Baby None Known',
      allergy_status: 'none_known',
      allergies: [],
    };

    server.use(
      http.get('/api/v1/auth/me', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { doctor: activeDoctor },
        }),
      ),
      http.get('/api/v1/patients', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [unknownPatient, noneKnownPatient],
          meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
        }),
      ),
    );

    const { unmount } = renderApp(undefined, { initialEntries: ['/patients'] });

    expect(await screen.findByText('Baby Unknown Allergy')).toBeInTheDocument();
    const unknownBadge = screen.getByText(en.patients.allergyUnknownBadge).closest('[data-allergy-status]');
    const noneKnownBadge = screen.getByText(en.patients.allergyNoneKnownBadge).closest('[data-allergy-status]');

    expect(unknownBadge).toHaveAttribute('data-allergy-status', 'unknown');
    expect(noneKnownBadge).toHaveAttribute('data-allergy-status', 'none_known');
    expect(unknownBadge?.className).toContain('amber');
    expect(unknownBadge?.className).toContain('border-dashed');
    expect(noneKnownBadge?.className).toContain('emerald');
    expect(noneKnownBadge?.className).not.toContain('border-dashed');

    unmount();

    // Profile banner distinction: unknown vs none_known
    setupCommonHandlers({ current: unknownPatient });
    const r1 = renderApp(undefined, { initialEntries: ['/patients/PAT-ALG-UNK'] });
    const unkBanner = await screen.findByTestId('patient-allergy-banner');
    expect(unkBanner).toHaveAttribute('data-allergy-status', 'unknown');
    expect(unkBanner.className).toContain('amber');
    expect(unkBanner.className).toContain('border-dashed');
    expect(within(unkBanner).getByText(en.patients.allergyUnknownTitle)).toBeInTheDocument();
    r1.unmount();

    setupCommonHandlers({ current: noneKnownPatient });
    renderApp(undefined, { initialEntries: ['/patients/PAT-ALG-NKA'] });
    const nkaBanner = await screen.findByTestId('patient-allergy-banner');
    expect(nkaBanner).toHaveAttribute('data-allergy-status', 'none_known');
    expect(nkaBanner.className).toContain('emerald');
    expect(within(nkaBanner).getByText(en.patients.allergyNoneKnownTitle)).toBeInTheDocument();
  });

  it('4. requires explicit confirmation checkbox when clearing allergies, sends allergies: [], and expands profile change history', async () => {
    const user = userEvent.setup();
    setAuthToken('test-doctor-token');

    const patientRef = { current: { ...baseClinicalPatient } };
    const historyEvents: PatientClinicalProfileEvent[] = [];
    let receivedPatch: Record<string, unknown> | null = null;

    setupCommonHandlers(patientRef);
    server.use(
      http.get('/api/v1/patients/PAT-CP-100/clinical-profile-history', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: historyEvents,
          meta: { total_events: historyEvents.length },
        }),
      ),
      http.patch('/api/v1/patients/PAT-CP-100/clinical-profile', async ({ request }) => {
        receivedPatch = (await request.json()) as Record<string, unknown>;
        const ev: PatientClinicalProfileEvent = {
          event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5E2',
          patient_id: 'PAT-CP-100',
          changed_fields: ['bed_number', 'allergy_status', 'allergies'],
          old_values: {
            bed_number: 'PICU-B4',
            allergy_status: 'has_allergies',
            allergies: ['Penicillin', 'Peanuts'],
          },
          new_values: {
            bed_number: 'WARD-12',
            allergy_status: 'none_known',
            allergies: [],
          },
          changed_by: {
            doctor_id: activeDoctor.doctor_id,
            full_name: activeDoctor.full_name,
            is_deactivated: false,
          },
          created_at: '2026-12-20T12:00:00Z',
        };
        patientRef.current = {
          ...patientRef.current,
          bed_number: 'WARD-12',
          allergy_status: 'none_known',
          allergies: [],
          clinical_profile_last_event_id: ev.event_id,
        };
        historyEvents.unshift(ev);
        return HttpResponse.json({
          success: true,
          message: 'Patient clinical profile updated successfully.',
          data: { patient: patientRef.current, event: ev },
        });
      }),
    );

    renderApp(undefined, { initialEntries: ['/patients/PAT-CP-100'] });

    expect(await screen.findByText('Baby Layla Mostafa')).toBeInTheDocument();

    await user.click(
      screen.getByRole('button', { name: en.patients.editClinicalProfileAction }),
    );
    const dialog = await screen.findByRole('dialog');

    // Change bed number
    const bedInput = within(dialog).getByLabelText(en.patients.bedNumberLabel);
    await user.clear(bedInput);
    await user.type(bedInput, 'WARD-12');

    // Switch allergy status from has_allergies to none_known
    await user.click(within(dialog).getByText(en.patients.allergyNoneKnownBadge));

    // Confirmation callout appears; submitting without checking fails client validation
    expect(
      within(dialog).getByText(en.patients.allergiesClearConfirmTitle),
    ).toBeInTheDocument();

    await user.click(
      within(dialog).getByRole('button', {
        name: en.patients.editClinicalProfileSubmit,
      }),
    );
    expect(
      await within(dialog).findByText(en.validation.allergiesClearConfirmRequired),
    ).toBeInTheDocument();
    expect(receivedPatch).toBeNull();

    // Check confirmation checkbox and submit
    await user.click(
      within(dialog).getByLabelText(en.patients.allergiesClearConfirmCheckbox),
    );
    await user.click(
      within(dialog).getByRole('button', {
        name: en.patients.editClinicalProfileSubmit,
      }),
    );

    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    expect(receivedPatch).toMatchObject({
      last_event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5E1',
      bed_number: 'WARD-12',
      allergy_status: 'none_known',
      allergies: [],
    });

    // Profile now shows NKA banner and WARD-12
    expect(screen.getByTestId('patient-allergy-banner')).toHaveAttribute(
      'data-allergy-status',
      'none_known',
    );
    expect(screen.getByText(/WARD-12/)).toBeInTheDocument();

    // Expand clinical profile change history
    await user.click(
      screen.getByRole('button', {
        name: en.patients.clinicalProfileHistoryToggleShow,
      }),
    );
    expect(
      await screen.findByText(en.patients.clinicalProfileHistoryTitle),
    ).toBeInTheDocument();
    expect(screen.getByText('PICU-B4')).toBeInTheDocument();
    expect(screen.getByText('Penicillin, Peanuts')).toBeInTheDocument();
  });

  it('5. handles 409 conflict by reloading latest server data in modal and allowing doctor to re-apply changes', async () => {
    const user = userEvent.setup();
    setAuthToken('test-doctor-token');

    const patientRef = { current: { ...baseClinicalPatient } };
    let patchAttempts = 0;
    const sentLastEventIds: Array<string | null> = [];

    setupCommonHandlers(patientRef);
    server.use(
      http.patch('/api/v1/patients/PAT-CP-100/clinical-profile', async ({ request }) => {
        patchAttempts += 1;
        const body = (await request.json()) as Record<string, unknown>;
        sentLastEventIds.push((body.last_event_id as string | null) ?? null);

        if (patchAttempts === 1) {
          // Simulate another doctor having updated bed_number to ICU-9 first
          patientRef.current = {
            ...patientRef.current,
            bed_number: 'ICU-9',
            clinical_profile_last_event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5E9',
          };
          return HttpResponse.json(
            {
              success: false,
              message: 'The patient clinical profile was updated by another clinician.',
              error: { code: 'clinical_profile_conflict' },
              meta: { current_last_event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5E9' },
            },
            { status: 409 },
          );
        }

        patientRef.current = {
          ...patientRef.current,
          main_diagnosis: String(body.main_diagnosis ?? ''),
          clinical_profile_last_event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5EA',
        };
        return HttpResponse.json({
          success: true,
          message: 'Patient clinical profile updated successfully.',
          data: {
            patient: patientRef.current,
            event: {
              event_id: '01JFN5X0Q2M8T7R4V9W1Y3Z5EA',
              patient_id: 'PAT-CP-100',
              changed_fields: ['main_diagnosis'],
              old_values: { main_diagnosis: 'Acute bronchiolitis' },
              new_values: { main_diagnosis: 'RSV bronchiolitis' },
              changed_by: {
                doctor_id: activeDoctor.doctor_id,
                full_name: activeDoctor.full_name,
                is_deactivated: false,
              },
              created_at: '2026-12-20T12:15:00Z',
            },
          },
        });
      }),
    );

    renderApp(undefined, { initialEntries: ['/patients/PAT-CP-100'] });
    expect(await screen.findByText('Baby Layla Mostafa')).toBeInTheDocument();

    await user.click(
      screen.getByRole('button', { name: en.patients.editClinicalProfileAction }),
    );
    const dialog = await screen.findByRole('dialog');

    const diagInput = within(dialog).getByLabelText(en.patients.mainDiagnosisLabel);
    await user.clear(diagInput);
    await user.type(diagInput, 'RSV bronchiolitis');
    await user.click(
      within(dialog).getByRole('button', {
        name: en.patients.editClinicalProfileSubmit,
      }),
    );

    // Conflict banner appears and latest server bed number (ICU-9) is reloaded into the modal
    expect(
      await within(dialog).findByText(en.patients.clinicalProfileConflictBanner),
    ).toBeInTheDocument();
    expect(within(dialog).getByLabelText(en.patients.bedNumberLabel)).toHaveValue(
      'ICU-9',
    );

    // Doctor re-applies diagnosis change and saves with refreshed last_event_id
    const reloadedDiagInput = within(dialog).getByLabelText(
      en.patients.mainDiagnosisLabel,
    );
    await user.clear(reloadedDiagInput);
    await user.type(reloadedDiagInput, 'RSV bronchiolitis');
    await user.click(
      within(dialog).getByRole('button', {
        name: en.patients.editClinicalProfileSubmit,
      }),
    );

    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    expect(sentLastEventIds).toEqual([
      '01JFN5X0Q2M8T7R4V9W1Y3Z5E1',
      '01JFN5X0Q2M8T7R4V9W1Y3Z5E9',
    ]);
    expect(screen.getByText('RSV bronchiolitis')).toBeInTheDocument();
  });

  it('6. keeps en.ts and ar.ts translation keys in complete parity for clinical profile fields', () => {
    expect(Object.keys(ar.patients.clinicalFieldNames).sort()).toEqual(
      Object.keys(en.patients.clinicalFieldNames).sort(),
    );
    expect(ar.patients.latestWeightVerifyWarning).toBeTruthy();
    expect(ar.patients.allergyUnknownTitle).not.toBe(ar.patients.allergyNoneKnownTitle);
    expect(ar.errors.clinical_profile_conflict).toBeTruthy();
  });
});
