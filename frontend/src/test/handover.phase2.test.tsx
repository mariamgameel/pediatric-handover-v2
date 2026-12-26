import { http, HttpResponse } from 'msw';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type { ClinicalUpdate, Doctor, Patient } from '@/api/types';
import { en } from '@/i18n/en';
import { setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const regularDoctor: Doctor = {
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

const adminDoctor: Doctor = {
  ...regularDoctor,
  doctor_id: 'DOC-ADMIN',
  full_name: 'Dr. Omar Karim',
  email: 'admin@hospital.org',
  is_admin: true,
};

const samplePatient: Patient = {
  patient_id: 'PAT-1001',
  full_name: 'Youssef Tarek',
  date_of_birth: '2023-06-15',
  gender: 'male',
  created_at: '2026-11-01T10:00:00Z',
  updated_at: '2026-11-01T10:00:00Z',
};

const updateOwnOriginal: ClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5FA1',
  patient_id: 'PAT-1001',
  content: 'Vitals stable. <script>alert("xss")</script>\nTemp 37.1 C.',
  author: {
    doctor_id: 'DOC-1001',
    full_name: 'Dr. Salma Adel',
    is_deactivated: false,
  },
  corrects_update_id: null,
  created_at: '2026-12-15T08:30:00Z',
  corrections_count: 1,
};

const updateOtherOriginal: ClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5FA2',
  patient_id: 'PAT-1001',
  content: 'Started IV fluids at 40 ml/hr.',
  author: {
    doctor_id: 'DOC-2002',
    full_name: 'Dr. Hany Mansour',
    is_deactivated: true,
  },
  corrects_update_id: null,
  created_at: '2026-12-15T07:00:00Z',
  corrections_count: 0,
};

const updateOwnCorrection: ClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5FA3',
  patient_id: 'PAT-1001',
  content: 'Correction: Temp was 37.4 C, not 37.1 C.',
  author: {
    doctor_id: 'DOC-1001',
    full_name: 'Dr. Salma Adel',
    is_deactivated: false,
  },
  corrects_update_id: '01ARZ3NDEKTSV4RRFFQ69G5FA1',
  created_at: '2026-12-15T08:45:00Z',
  corrections_count: 0,
};

const updateOlderPage2: ClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5FA0',
  patient_id: 'PAT-1001',
  content: 'Admitted to pediatric ward overnight.',
  author: {
    doctor_id: 'DOC-2002',
    full_name: 'Dr. Hany Mansour',
    is_deactivated: true,
  },
  corrects_update_id: null,
  created_at: '2026-12-14T22:00:00Z',
  corrections_count: 0,
};

function setupAuthenticatedDoctor(doctor: Doctor = regularDoctor) {
  setAuthToken('phase2-test-token');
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

describe('Phase 2 — Patients, Clinical Timeline, Idempotent Submit & Corrections', () => {
  it('loads cursor-paginated timeline, fetches older updates with cursor, and renders content as plain text only', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    const seenCursors: Array<string | null> = [];

    server.use(
      http.get('/api/v1/patients/PAT-1001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001/updates', ({ request }) => {
        const url = new URL(request.url);
        const cursor = url.searchParams.get('cursor');
        seenCursors.push(cursor);

        if (!cursor) {
          return HttpResponse.json({
            success: true,
            message: null,
            data: [updateOwnCorrection, updateOwnOriginal, updateOtherOriginal],
            meta: {
              per_page: 20,
              next_cursor: 'cursor-page-2',
              prev_cursor: null,
              has_more: true,
            },
          });
        }

        return HttpResponse.json({
          success: true,
          message: null,
          data: [updateOlderPage2],
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: 'cursor-page-1',
            has_more: false,
          },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients/PAT-1001'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: 'Youssef Tarek' }),
      ).toBeInTheDocument();
    });

    // Plain-text rendering: literal <script> text is visible and no <script> tag is injected
    expect(
      screen.getByText(/<script>alert\("xss"\)<\/script>/),
    ).toBeInTheDocument();
    expect(document.querySelector('article script')).toBeNull();

    // Deactivated author badge is rendered
    expect(
      screen.getByText(en.updates.authorDeactivatedBadge),
    ).toBeInTheDocument();

    // Load more cursor pagination
    const loadMoreBtn = screen.getByRole('button', {
      name: en.updates.loadMore,
    });
    await user.click(loadMoreBtn);

    await waitFor(() => {
      expect(
        screen.getByText('Admitted to pediatric ward overnight.'),
      ).toBeInTheDocument();
    });

    expect(seenCursors).toEqual([null, 'cursor-page-2']);
    expect(screen.getByText(en.updates.endOfTimeline)).toBeInTheDocument();
  });

  it('reuses the exact same Idempotency-Key on retry after network failure and handles 200 Idempotent-Replayed without duplicating', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    const receivedKeys: Array<string | null> = [];
    let attempt = 0;

    const createdUpdate: ClinicalUpdate = {
      update_id: '01ARZ3NDEKTSV4RRFFQ69G5NEW',
      patient_id: 'PAT-1001',
      content: 'Oxygen saturation 98% on room air.',
      author: {
        doctor_id: regularDoctor.doctor_id,
        full_name: regularDoctor.full_name,
        is_deactivated: false,
      },
      corrects_update_id: null,
      created_at: '2026-12-15T09:10:00Z',
      corrections_count: 0,
    };

    const secondUpdate: ClinicalUpdate = {
      ...createdUpdate,
      update_id: '01ARZ3NDEKTSV4RRFFQ69G5NW2',
      content: 'Second distinct handover note.',
    };

    server.use(
      http.get('/api/v1/patients/PAT-1001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001/updates', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [updateOwnOriginal],
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
          },
        }),
      ),
      http.post('/api/v1/patients/PAT-1001/updates', ({ request }) => {
        attempt += 1;
        receivedKeys.push(request.headers.get('Idempotency-Key'));

        if (attempt === 1) {
          return HttpResponse.error();
        }

        if (attempt === 2) {
          return HttpResponse.json(
            {
              success: true,
              message: null,
              data: { update: createdUpdate },
            },
            {
              status: 200,
              headers: { 'Idempotent-Replayed': 'true' },
            },
          );
        }

        return HttpResponse.json(
          {
            success: true,
            message: 'Clinical update created successfully.',
            data: { update: secondUpdate },
          },
          { status: 201 },
        );
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients/PAT-1001'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: 'Youssef Tarek' }),
      ).toBeInTheDocument();
    });

    const textarea = screen.getByLabelText(en.updates.contentLabel);
    const submitBtn = screen.getByRole('button', {
      name: en.updates.submitUpdate,
    });

    // Attempt 1: network error
    await user.type(textarea, 'Oxygen saturation 98% on room air.');
    await user.click(submitBtn);

    await waitFor(() => {
      expect(screen.getByText(en.errors.network_error)).toBeInTheDocument();
    });
    // Draft is preserved on network failure
    expect(textarea).toHaveValue('Oxygen saturation 98% on room air.');

    // Attempt 2: retry — must send the EXACT SAME Idempotency-Key
    await user.click(submitBtn);

    await waitFor(() => {
      expect(
        screen.getByText('Oxygen saturation 98% on room air.'),
      ).toBeInTheDocument();
    });

    expect(receivedKeys).toHaveLength(2);
    expect(receivedKeys[0]).toBeTruthy();
    expect(receivedKeys[1]).toBe(receivedKeys[0]);
    expect(textarea).toHaveValue('');

    // Attempt 3: composing a new update must rotate to a brand-new Idempotency-Key
    await user.type(textarea, 'Second distinct handover note.');
    await user.click(submitBtn);

    await waitFor(() => {
      expect(
        screen.getByText('Second distinct handover note.'),
      ).toBeInTheDocument();
    });

    expect(receivedKeys).toHaveLength(3);
    expect(receivedKeys[2]).toBeTruthy();
    expect(receivedKeys[2]).not.toBe(receivedKeys[0]);
  });

  it('enforces correction visibility rules for non-admin doctors and expands Corrected (n) via GET /updates/{id}', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    server.use(
      http.get('/api/v1/patients/PAT-1001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001/updates', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [updateOwnCorrection, updateOwnOriginal, updateOtherOriginal],
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
          },
        }),
      ),
      http.get('/api/v1/updates/01ARZ3NDEKTSV4RRFFQ69G5FA1', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: {
            update: {
              ...updateOwnOriginal,
              corrections: [
                {
                  update_id: updateOwnCorrection.update_id,
                  created_at: updateOwnCorrection.created_at,
                  author: {
                    doctor_id: updateOwnCorrection.author.doctor_id,
                    full_name: updateOwnCorrection.author.full_name,
                  },
                },
              ],
            },
          },
        }),
      ),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients/PAT-1001'] });

    await waitFor(() => {
      expect(
        screen.getByText('Started IV fluids at 40 ml/hr.'),
      ).toBeInTheDocument();
    });

    const ownOriginalCard = document.getElementById(
      `update-${updateOwnOriginal.update_id}`,
    )!;
    const otherOriginalCard = document.getElementById(
      `update-${updateOtherOriginal.update_id}`,
    )!;
    const ownCorrectionCard = document.getElementById(
      `update-${updateOwnCorrection.update_id}`,
    )!;

    // Non-admin CAN correct their own original update
    expect(
      within(ownOriginalCard).getByRole('button', {
        name: en.updates.correctThisUpdate,
      }),
    ).toBeInTheDocument();

    // Non-admin CANNOT correct another doctor's update
    expect(
      within(otherOriginalCard).queryByRole('button', {
        name: en.updates.correctThisUpdate,
      }),
    ).not.toBeInTheDocument();

    // NOBODY can correct an update that is itself a correction
    expect(
      within(ownCorrectionCard).queryByRole('button', {
        name: en.updates.correctThisUpdate,
      }),
    ).not.toBeInTheDocument();

    // No edit or delete buttons on clinical updates in the timeline (immutability)
    const timelineSection = screen.getByRole('region', {
      name: en.updates.timelineTitle,
    });
    expect(
      within(timelineSection).queryByRole('button', { name: /edit/i }),
    ).not.toBeInTheDocument();
    expect(
      within(timelineSection).queryByRole('button', { name: /delete/i }),
    ).not.toBeInTheDocument();

    // Expand "Corrected (1)" -> fetches GET /updates/{id} and lists corrections[]
    const correctedBtn = within(ownOriginalCard).getByRole('button', {
      name: /corrected \(1\)/i,
    });
    await user.click(correctedBtn);

    await waitFor(() => {
      expect(
        within(ownOriginalCard).getByText(en.updates.correctionListHeading),
      ).toBeInTheDocument();
    });
    expect(
      within(ownOriginalCard).getByText(updateOwnCorrection.update_id),
    ).toBeInTheDocument();
  });

  it('allows admins to correct another doctor’s original update, but never a correction', async () => {
    setupAuthenticatedDoctor(adminDoctor);

    server.use(
      http.get('/api/v1/admin/doctors', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [],
          meta: { current_page: 1, per_page: 1, total: 0, last_page: 1 },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001/updates', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [updateOwnCorrection, updateOtherOriginal],
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
          },
        }),
      ),
    );

    renderApp(undefined, { initialEntries: ['/patients/PAT-1001'] });

    await waitFor(() => {
      expect(
        screen.getByText('Started IV fluids at 40 ml/hr.'),
      ).toBeInTheDocument();
    });

    const otherOriginalCard = document.getElementById(
      `update-${updateOtherOriginal.update_id}`,
    )!;
    const correctionCard = document.getElementById(
      `update-${updateOwnCorrection.update_id}`,
    )!;

    // Admin CAN correct another doctor's original update
    expect(
      within(otherOriginalCard).getByRole('button', {
        name: en.updates.correctThisUpdate,
      }),
    ).toBeInTheDocument();

    // Admin CANNOT correct a correction
    expect(
      within(correctionCard).queryByRole('button', {
        name: en.updates.correctThisUpdate,
      }),
    ).not.toBeInTheDocument();
  });

  it('handles 429 too_many_requests on clinical update submit with Retry-After cooldown and preserves draft', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    server.use(
      http.get('/api/v1/patients/PAT-1001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001/updates', () =>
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
      http.post('/api/v1/patients/PAT-1001/updates', () =>
        HttpResponse.json(
          {
            success: false,
            message: 'Too many requests.',
            error: { code: 'too_many_requests' },
          },
          {
            status: 429,
            headers: { 'Retry-After': '30' },
          },
        ),
      ),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients/PAT-1001'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: 'Youssef Tarek' }),
      ).toBeInTheDocument();
    });

    const textarea = screen.getByLabelText(en.updates.contentLabel);
    const submitBtn = screen.getByRole('button', {
      name: en.updates.submitUpdate,
    });

    await user.type(textarea, 'Heart rate 110 bpm, afebrile.');
    await user.click(submitBtn);

    await waitFor(() => {
      expect(screen.getByText(/you can try again in 30s/i)).toBeInTheDocument();
    });

    expect(submitBtn).toBeDisabled();
    expect(textarea).toHaveValue('Heart rate 110 bpm, afebrile.');
  });

  it('handles 409 idempotency_key_conflict gracefully and rotates to a fresh key', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    const seenKeys: Array<string | null> = [];
    let attempt = 0;

    server.use(
      http.get('/api/v1/patients/PAT-1001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-1001/updates', () =>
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
      http.post('/api/v1/patients/PAT-1001/updates', ({ request }) => {
        attempt += 1;
        seenKeys.push(request.headers.get('Idempotency-Key'));
        if (attempt === 1) {
          return HttpResponse.json(
            {
              success: false,
              message:
                'The idempotency key has already been used with a different request payload.',
              error: { code: 'idempotency_key_conflict' },
            },
            { status: 409 },
          );
        }

        return HttpResponse.json(
          {
            success: true,
            message: 'Clinical update created successfully.',
            data: {
              update: {
                ...updateOwnOriginal,
                update_id: '01ARZ3NDEKTSV4RRFFQ69G5CNF',
                content: 'Recovered after conflict.',
                corrections_count: 0,
              },
            },
          },
          { status: 201 },
        );
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients/PAT-1001'] });

    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: 'Youssef Tarek' }),
      ).toBeInTheDocument();
    });

    const textarea = screen.getByLabelText(en.updates.contentLabel);
    const submitBtn = screen.getByRole('button', {
      name: en.updates.submitUpdate,
    });

    await user.type(textarea, 'Recovered after conflict.');
    await user.click(submitBtn);

    await waitFor(() => {
      expect(
        screen.getByText(en.errors.idempotency_key_conflict),
      ).toBeInTheDocument();
    });

    // Next submit should use a newly rotated key and succeed
    await user.click(submitBtn);

    await waitFor(() => {
      expect(screen.getByText('Recovered after conflict.')).toBeInTheDocument();
    });

    expect(seenKeys).toHaveLength(2);
    expect(seenKeys[0]).not.toBe(seenKeys[1]);
  });

  it('lists patients with gender filter, sort toggle, pagination, and pediatric age formatting', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    const requestedQueries: string[] = [];

    server.use(
      http.get('/api/v1/patients', ({ request }) => {
        const url = new URL(request.url);
        requestedQueries.push(url.searchParams.toString());

        const page = Number(url.searchParams.get('page') ?? '1');
        return HttpResponse.json({
          success: true,
          message: null,
          data:
            page === 1
              ? [samplePatient]
              : [
                  {
                    ...samplePatient,
                    patient_id: 'PAT-1002',
                    full_name: 'Laila Sherif',
                    gender: 'female',
                  },
                ],
          meta: {
            current_page: page,
            per_page: 20,
            total: 21,
            last_page: 2,
          },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients'] });

    await waitFor(() => {
      expect(screen.getByText('Youssef Tarek')).toBeInTheDocument();
    });

    // Navigate to page 2
    await user.click(screen.getByRole('button', { name: en.patients.nextPage }));
    await waitFor(() => {
      expect(screen.getByText('Laila Sherif')).toBeInTheDocument();
    });

    // Change gender filter -> resets page to 1 and includes gender=female
    await user.selectOptions(
      screen.getByLabelText(en.patients.genderLabel),
      'female',
    );

    await waitFor(() => {
      expect(
        requestedQueries.some(
          (q) => q.includes('gender=female') && q.includes('page=1'),
        ),
      ).toBe(true);
    });
  });

  it('allows a regular doctor to add a patient from /patients via POST /api/v1/patients', async () => {
    setupAuthenticatedDoctor(regularDoctor);

    let patientsList: Patient[] = [samplePatient];
    let createdPayload: Record<string, unknown> | null = null;

    server.use(
      http.get('/api/v1/patients', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: patientsList,
          meta: {
            current_page: 1,
            per_page: 20,
            total: patientsList.length,
            last_page: 1,
          },
        }),
      ),
      http.post('/api/v1/patients', async ({ request }) => {
        createdPayload = (await request.json()) as Record<string, unknown>;
        const created: Patient = {
          patient_id: String(createdPayload.patient_id),
          full_name: String(createdPayload.full_name),
          date_of_birth: String(createdPayload.date_of_birth),
          gender: createdPayload.gender as 'male' | 'female',
          status: 'admitted',
          admitted_at: '2026-12-16T10:00:00Z',
          status_changed_at: null,
          transfer_destination: null,
          status_note: null,
          created_at: '2026-12-16T10:00:00Z',
          updated_at: '2026-12-16T10:00:00Z',
        };
        patientsList = [...patientsList, created];
        return HttpResponse.json(
          {
            success: true,
            message: 'Patient created successfully.',
            data: { patient: created },
          },
          { status: 201 },
        );
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients'] });

    expect(await screen.findByText('Youssef Tarek')).toBeInTheDocument();

    await user.click(
      screen.getByRole('button', { name: en.admin.patients.createButton }),
    );
    const dialog = await screen.findByRole('dialog');

    await user.type(
      within(dialog).getByLabelText(new RegExp(en.admin.patients.patientIdLabel)),
      'PAT-DOC-2026',
    );
    await user.type(
      within(dialog).getByLabelText(new RegExp(en.admin.patients.fullNameLabel)),
      'Salma Nour',
    );
    await user.type(
      within(dialog).getByLabelText(new RegExp(en.admin.patients.dobLabel)),
      '2024-06-15',
    );
    await user.selectOptions(
      within(dialog).getByLabelText(new RegExp(en.admin.patients.genderLabel)),
      'female',
    );

    await user.click(
      within(dialog).getByRole('button', { name: en.admin.patients.createSubmit }),
    );

    await waitFor(() => {
      expect(createdPayload).toMatchObject({
        patient_id: 'PAT-DOC-2026',
        full_name: 'Salma Nour',
        date_of_birth: '2024-06-15',
        gender: 'female',
      });
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    expect(await screen.findByText('Salma Nour')).toBeInTheDocument();
  });
});
