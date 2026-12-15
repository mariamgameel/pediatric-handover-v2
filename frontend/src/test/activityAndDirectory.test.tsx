import { http, HttpResponse } from 'msw';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import type {
  ClinicalUpdate,
  Doctor,
  DoctorDirectoryEntry,
  Patient,
  RecentClinicalUpdate,
} from '@/api/types';
import { en } from '@/i18n/en';
import { setAuthToken } from '@/lib/session';
import { renderApp } from './renderWithProviders';
import { server } from './server';

const activeDoctor: Doctor = {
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

const samplePatient: Patient = {
  patient_id: 'PAT-9001',
  full_name: 'Baby Mariam Khaled',
  date_of_birth: '2026-11-10',
  gender: 'female',
  created_at: '2026-11-10T10:00:00Z',
  updated_at: '2026-11-10T10:00:00Z',
};

const directoryEntries: DoctorDirectoryEntry[] = [
  {
    doctor_id: 'DOC-1001',
    full_name: 'Dr. Salma Adel',
    is_deactivated: false,
  },
  {
    doctor_id: 'DOC-2002',
    full_name: 'Dr. Hany Former',
    is_deactivated: true,
  },
];

const recentUpdate1: RecentClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5RC1',
  patient_id: 'PAT-9001',
  patient: {
    patient_id: 'PAT-9001',
    full_name: 'Baby Mariam Khaled',
  },
  content: 'Afebrile, tolerating feeds well. <b>plain text</b>',
  author: {
    doctor_id: 'DOC-1001',
    full_name: 'Dr. Salma Adel',
    is_deactivated: false,
  },
  corrects_update_id: null,
  created_at: '2026-12-15T09:30:00Z',
  corrections_count: 1,
};

const recentUpdate2: RecentClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5RC2',
  patient_id: 'PAT-9002',
  patient: {
    patient_id: 'PAT-9002',
    full_name: 'Omar Sherif',
  },
  content: 'Correction: O2 sat was 97%.',
  author: {
    doctor_id: 'DOC-2002',
    full_name: 'Dr. Hany Former',
    is_deactivated: true,
  },
  corrects_update_id: '01ARZ3NDEKTSV4RRFFQ69G5RC0',
  created_at: '2026-12-15T08:15:00Z',
  corrections_count: 0,
};

const patientUpdateByHany: ClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5PT2',
  patient_id: 'PAT-9001',
  content: 'Night shift note by Dr. Hany.',
  author: {
    doctor_id: 'DOC-2002',
    full_name: 'Dr. Hany Former',
    is_deactivated: true,
  },
  corrects_update_id: null,
  created_at: '2026-12-15T07:00:00Z',
  corrections_count: 0,
};

const patientUpdateBySalma: ClinicalUpdate = {
  update_id: '01ARZ3NDEKTSV4RRFFQ69G5PT1',
  patient_id: 'PAT-9001',
  content: 'Morning shift note by Dr. Salma.',
  author: {
    doctor_id: 'DOC-1001',
    full_name: 'Dr. Salma Adel',
    is_deactivated: false,
  },
  corrects_update_id: null,
  created_at: '2026-12-15T09:00:00Z',
  corrections_count: 0,
};

function setupAuth() {
  setAuthToken('activity-test-token');
  server.use(
    http.get('/api/v1/auth/me', () =>
      HttpResponse.json({
        success: true,
        message: null,
        data: { doctor: activeDoctor },
      }),
    ),
  );
}

describe('Recent Activity (/activity) & Doctor Directory Filter', () => {
  it('loads cursor-paginated recent updates, filters with My updates only & since, and links cards to patient timeline', async () => {
    setupAuth();

    const receivedQueries: string[] = [];

    server.use(
      http.get('/api/v1/updates/recent', ({ request }) => {
        const url = new URL(request.url);
        receivedQueries.push(url.searchParams.toString());

        const cursor = url.searchParams.get('cursor');
        const doctorId = url.searchParams.get('doctor_id');

        if (doctorId === 'DOC-1001') {
          return HttpResponse.json({
            success: true,
            message: null,
            data: [recentUpdate1],
            meta: {
              per_page: 20,
              next_cursor: null,
              prev_cursor: null,
              has_more: false,
            },
          });
        }

        if (!cursor) {
          return HttpResponse.json({
            success: true,
            message: null,
            data: [recentUpdate1],
            meta: {
              per_page: 20,
              next_cursor: 'recent-cursor-2',
              prev_cursor: null,
              has_more: true,
            },
          });
        }

        return HttpResponse.json({
          success: true,
          message: null,
          data: [recentUpdate2],
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: 'recent-cursor-1',
            has_more: false,
          },
        });
      }),
      http.get('/api/v1/patients/PAT-9001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/patients/PAT-9001/updates', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: [patientUpdateBySalma],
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
    renderApp(undefined, { initialEntries: ['/activity'] });

    await waitFor(() => {
      expect(screen.getByText('Baby Mariam Khaled')).toBeInTheDocument();
    });

    // Plain-text rendering (literal <b> tag shown) and Corrected (1) badge
    expect(screen.getByText(/<b>plain text<\/b>/)).toBeInTheDocument();
    expect(screen.getByText('Corrected (1)')).toBeInTheDocument();

    // Cursor pagination "Load more"
    await user.click(
      screen.getByRole('button', { name: en.updates.loadMore }),
    );
    await waitFor(() => {
      expect(screen.getByText('Omar Sherif')).toBeInTheDocument();
    });
    expect(screen.getByText(en.updates.correctionBadge)).toBeInTheDocument();
    expect(
      screen.getByText(en.updates.authorDeactivatedBadge),
    ).toBeInTheDocument();

    // Filter "My updates only" -> sends doctor_id=DOC-1001
    await user.click(
      screen.getByRole('button', { name: en.updates.filterOnlyMine }),
    );
    await waitFor(() => {
      expect(
        receivedQueries.some((q) => q.includes('doctor_id=DOC-1001')),
      ).toBe(true);
    });
    expect(screen.queryByText('Omar Sherif')).not.toBeInTheDocument();

    // Filter "since" preset -> sends since=...
    await user.selectOptions(
      screen.getByLabelText(en.updates.filterSinceLabel),
      '24h',
    );
    await waitFor(() => {
      expect(receivedQueries.some((q) => q.includes('since='))).toBe(true);
    });

    // Clicking patient link navigates to patient's handover timeline
    await user.click(screen.getByRole('link', { name: /Baby Mariam Khaled/i }));
    await waitFor(() => {
      expect(
        screen.getByRole('heading', { name: 'Baby Mariam Khaled' }),
      ).toBeInTheDocument();
    });
  });

  it('filters patient timeline via searchable Doctor Directory dropdown showing Deactivated tag', async () => {
    setupAuth();

    const directorySearches: Array<string | null> = [];
    const timelineDoctorFilters: Array<string | null> = [];

    server.use(
      http.get('/api/v1/patients/PAT-9001', () =>
        HttpResponse.json({
          success: true,
          message: null,
          data: { patient: samplePatient },
        }),
      ),
      http.get('/api/v1/doctors/directory', ({ request }) => {
        const url = new URL(request.url);
        const search = url.searchParams.get('search');
        directorySearches.push(search);

        const filtered = search
          ? directoryEntries.filter(
              (d) =>
                d.full_name.toLowerCase().includes(search.toLowerCase()) ||
                d.doctor_id.toLowerCase().includes(search.toLowerCase()),
            )
          : directoryEntries;

        return HttpResponse.json({
          success: true,
          message: null,
          data: filtered,
          meta: {
            current_page: 1,
            per_page: 20,
            total: filtered.length,
            last_page: 1,
          },
        });
      }),
      http.get('/api/v1/patients/PAT-9001/updates', ({ request }) => {
        const url = new URL(request.url);
        const doctorId = url.searchParams.get('doctor_id');
        timelineDoctorFilters.push(doctorId);

        const items =
          doctorId === 'DOC-2002'
            ? [patientUpdateByHany]
            : doctorId === 'DOC-1001'
              ? [patientUpdateBySalma]
              : [patientUpdateBySalma, patientUpdateByHany];

        return HttpResponse.json({
          success: true,
          message: null,
          data: items,
          meta: {
            per_page: 20,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
          },
        });
      }),
    );

    const user = userEvent.setup();
    renderApp(undefined, { initialEntries: ['/patients/PAT-9001'] });

    await waitFor(() => {
      expect(
        screen.getByText('Morning shift note by Dr. Salma.'),
      ).toBeInTheDocument();
    });
    expect(
      screen.getByText('Night shift note by Dr. Hany.'),
    ).toBeInTheDocument();

    // Open searchable author dropdown backed by GET /doctors/directory
    await user.click(screen.getByRole('combobox', { name: en.updates.filterAuthorLabel }));

    const listbox = await screen.findByRole('listbox', {
      name: en.updates.filterAuthorLabel,
    });

    await waitFor(() => {
      expect(within(listbox).getByText('Dr. Hany Former')).toBeInTheDocument();
    });

    // Deactivated tag is displayed on historical deactivated authors
    expect(
      within(listbox).getByText(en.updates.authorDeactivatedBadge),
    ).toBeInTheDocument();

    // Debounced search inside directory dropdown
    const searchBox = screen.getByLabelText(
      en.updates.filterAuthorSearchPlaceholder,
    );
    await user.type(searchBox, 'Hany');

    await waitFor(() => {
      expect(directorySearches).toContain('Hany');
    });

    // Select Dr. Hany Former -> timeline filters by doctor_id=DOC-2002
    await user.click(within(listbox).getByText('Dr. Hany Former'));

    await waitFor(() => {
      expect(timelineDoctorFilters).toContain('DOC-2002');
    });
    expect(
      screen.queryByText('Morning shift note by Dr. Salma.'),
    ).not.toBeInTheDocument();
    expect(
      screen.getByText('Night shift note by Dr. Hany.'),
    ).toBeInTheDocument();

    // "My updates only" toggle still works and switches to DOC-1001
    await user.click(
      screen.getByRole('button', { name: en.updates.filterOnlyMine }),
    );
    await waitFor(() => {
      expect(timelineDoctorFilters).toContain('DOC-1001');
    });
    expect(
      screen.getByText('Morning shift note by Dr. Salma.'),
    ).toBeInTheDocument();
  });
});
