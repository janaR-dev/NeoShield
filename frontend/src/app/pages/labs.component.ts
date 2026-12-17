import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { Pagination } from '../core/models';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title } from '../core/utils';

interface LabRow {
  id: number;
  specimen_type: string;
  test_type: string;
  collected_at: string;
  resulted_at: string | null;
  status: string;
  notes: string | null;
  admission_id: number;
  admission_code: string;
  patient_code: string;
  unit_name: string;
  positive_isolates: number;
  organism: string | null;
}

interface LabDetail {
  test: LabRow;
  results: { id: number; analyte: string; value: string; unit: string; flag: string }[];
  isolates: { id: number; organism: string | null; is_positive: number; susceptibility_json: string | null }[];
}

interface AdmissionOption {
  id: number;
  admission_code: string;
  patient_code: string;
}

@Component({
  selector: 'app-labs',
  standalone: true,
  imports: [FormsModule, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Laboratory and microbiology' | t }}</h1>
          <p class="page__sub">
            {{ 'Records are entered here and stay laboratory findings. A positive culture becomes a surveillance event only after IPC review.' | t }}
          </p>
        </div>
        <div class="btn-row">
          @if (auth.has('labs.write')) {
            <button class="btn" type="button" (click)="toggle('form')">{{ 'New record' | t }}</button>
            <button class="btn btn--ghost" type="button" (click)="toggle('import')">{{ 'CSV import' | t }}</button>
          }
        </div>
      </div>

      @if (panel() === 'form') {
        <section class="card">
          <h2>{{ 'Enter a laboratory record' | t }}</h2>
          <form class="form-grid" (ngSubmit)="save()">
            <label class="field">
              {{ 'Admission' | t }}
              <select class="select" name="admission" [(ngModel)]="draft.admission_id" required>
                <option value="">{{ 'Select an active admission' | t }}</option>
                @for (admission of admissions(); track admission.id) {
                  <option [value]="admission.id">{{ admission.patient_code }} · {{ admission.admission_code }}</option>
                }
              </select>
            </label>
            <label class="field">
              {{ 'Specimen type' | t }}
              <select class="select" name="specimen" [(ngModel)]="draft.specimen_type">
                <option value="blood">{{ 'Blood' | t }}</option>
                <option value="csf">{{ 'CSF' | t }}</option>
                <option value="urine">{{ 'Urine' | t }}</option>
                <option value="swab">{{ 'Swab' | t }}</option>
                <option value="respiratory">{{ 'Respiratory' | t }}</option>
              </select>
            </label>
            <label class="field">
              {{ 'Test type' | t }}
              <input class="input" name="test_type" [(ngModel)]="draft.test_type" [placeholder]="'Blood culture / CRP' | t" required />
            </label>
            <label class="field">
              {{ 'Collected at' | t }}
              <input class="input" type="datetime-local" name="collected" [(ngModel)]="draft.collected_at" />
            </label>
            <label class="field">
              {{ 'Analyte (optional)' | t }}
              <input class="input" name="analyte" [(ngModel)]="draft.analyte" [placeholder]="'CRP' | t" />
            </label>
            <label class="field">
              {{ 'Value' | t }}
              <input class="input" name="value" [(ngModel)]="draft.value" placeholder="42" />
            </label>
            <label class="field">
              {{ 'Unit' | t }}
              <input class="input" name="unit" [(ngModel)]="draft.unit" [placeholder]="'mg/L' | t" />
            </label>
            <label class="field">
              {{ 'Organism (if growth)' | t }}
              <input class="input" name="organism" [(ngModel)]="draft.organism" placeholder="Klebsiella pneumoniae" />
            </label>
            <label class="field">
              {{ 'Culture result' | t }}
              <select class="select" name="positive" [(ngModel)]="draft.positive">
                <option value="no">{{ 'No growth' | t }}</option>
                <option value="yes">{{ 'Positive growth' | t }}</option>
              </select>
            </label>
            <label class="field" style="grid-column: 1 / -1">
              {{ 'Notes' | t }}
              <textarea class="textarea" name="notes" [(ngModel)]="draft.notes"></textarea>
            </label>
            <div class="form-actions">
              <button class="btn" type="submit" [disabled]="saving()">{{ (saving() ? 'Saving…' : 'Save record') | t }}</button>
            </div>
          </form>
        </section>
      }

      @if (panel() === 'import') {
        <section class="card">
          <h2>{{ 'Import laboratory records from CSV' | t }}</h2>
          <p class="card__hint">
            {{ 'Header:' | t }} admission_code,specimen_type,test_type,collected_at,analyte,value,unit,organism,positive
          </p>
          <textarea class="textarea" [(ngModel)]="csv" rows="8"
            placeholder="admission_code,specimen_type,test_type,collected_at,analyte,value,unit,organism,positive"></textarea>
          <div class="btn-row" style="margin-top:10px">
            <button class="btn" type="button" (click)="importCsv()" [disabled]="saving()">{{ 'Import' | t }}</button>
            <button class="btn btn--ghost" type="button" (click)="loadCsvSample()">{{ 'Load example row' | t }}</button>
          </div>
        </section>
      }

      <section class="card">
        <div class="toolbar">
          <label class="field" style="min-width:220px">
            {{ 'Search' | t }}
            <input class="input" type="search" [(ngModel)]="search" (keyup.enter)="load(1)" [placeholder]="'Patient code, specimen or test' | t" />
          </label>
          <label class="field">
            {{ 'Status' | t }}
            <select class="select" [(ngModel)]="status" (change)="load(1)">
              <option value="">{{ 'All statuses' | t }}</option>
              <option value="pending">{{ 'Pending' | t }}</option>
              <option value="resulted">{{ 'Resulted' | t }}</option>
              <option value="verified">{{ 'Verified' | t }}</option>
              <option value="rejected">{{ 'Rejected' | t }}</option>
            </select>
          </label>
          <button class="btn btn--ghost" type="button" (click)="load(1)">{{ 'Apply' | t }}</button>
          @if (loading()) {
            <span class="loading"><span class="spinner"></span>{{ 'Loading…' | t }}</span>
          }
        </div>

        <div class="table-wrap" style="margin-top:14px">
          <table class="table table--clickable table--stack">
            <thead>
              <tr><th>{{ 'Collected' | t }}</th><th>{{ 'Patient' | t }}</th><th>{{ 'Specimen' | t }}</th><th>{{ 'Test' | t }}</th><th>{{ 'Result' | t }}</th><th>{{ 'Status' | t }}</th><th>{{ 'Actions' | t }}</th></tr>
            </thead>
            <tbody>
              @for (row of rows(); track row.id) {
                <tr>
                  <td [attr.data-label]="'Collected' | t">{{ row.collected_at | nsDate:'datetime' }}</td>
                  <td class="mono" [attr.data-label]="'Patient' | t">{{ row.patient_code }}</td>
                  <td [attr.data-label]="'Specimen' | t">{{ label(row.specimen_type) | t }}</td>
                  <td [attr.data-label]="'Test' | t">{{ row.test_type }}</td>
                  <td [attr.data-label]="'Result' | t">
                    @if (row.positive_isolates > 0) {
                      <span class="badge badge--alert">{{ resultText(row) }}</span>
                    } @else {
                      <span class="badge badge--muted">{{ 'No growth' | t }}</span>
                    }
                  </td>
                  <td [attr.data-label]="'Status' | t"><span [class]="badge(row.status)">{{ label(row.status) | t }}</span></td>
                  <td [attr.data-label]="'Actions' | t">
                    <div class="btn-row">
                      <button class="btn btn--ghost btn--sm" type="button" (click)="inspect(row)">{{ 'View' | t }}</button>
                      @if (auth.has('labs.verify') && row.status === 'resulted') {
                        <button class="btn btn--sm" type="button" (click)="verify(row)">{{ 'Verify' | t }}</button>
                      }
                    </div>
                  </td>
                </tr>
              } @empty {
                <tr><td colspan="7" class="table__empty">{{ 'No laboratory records match these filters.' | t }}</td></tr>
              }
            </tbody>
          </table>
        </div>

        <div class="pager">
          <span class="muted small">{{ countText() }}</span>
          <div class="btn-row">
            <button class="btn btn--ghost btn--sm" type="button" [disabled]="meta().page <= 1" (click)="load(meta().page - 1)">{{ 'Previous' | t }}</button>
            <span class="small muted">{{ pageText() }}</span>
            <button class="btn btn--ghost btn--sm" type="button" [disabled]="meta().page >= meta().pages" (click)="load(meta().page + 1)">{{ 'Next' | t }}</button>
          </div>
        </div>
      </section>

      @if (detail(); as selected) {
        <section class="card">
          <div class="card__head">
            <div>
              <h2>{{ selected.test.test_type }} · {{ label(selected.test.specimen_type) | t }}</h2>
              <p class="card__hint">{{ selected.test.patient_code }} · {{ 'collected' | t }} {{ selected.test.collected_at | nsDate:'datetime' }}</p>
            </div>
            <button class="btn btn--ghost btn--sm" type="button" (click)="detail.set(null)">{{ 'Close' | t }}</button>
          </div>
          <div class="grid grid--2">
            <div>
              <h3>{{ 'Results' | t }}</h3>
              @for (result of selected.results; track result.id) {
                <p class="small" style="margin:6px 0">
                  <strong>{{ result.analyte }}</strong>: {{ result.value }} {{ result.unit }}
                  @if (result.flag) { <span class="badge badge--warn">{{ result.flag }}</span> }
                </p>
              }
              @if (selected.results.length === 0) {
                <p class="small muted">{{ 'No numeric results recorded.' | t }}</p>
              }
            </div>
            <div>
              <h3>{{ 'Culture isolate' | t }}</h3>
              @for (isolate of selected.isolates; track isolate.id) {
                <p class="small" style="margin:6px 0">
                  {{ isolate.organism || ('No organism identified' | t) }} ·
                  <span [class]="isolate.is_positive ? 'badge badge--alert' : 'badge badge--muted'">
                    {{ (isolate.is_positive ? 'positive' : 'negative') | t }}
                  </span>
                </p>
                @if (isolate.susceptibility_json) {
                  <p class="mono small muted" style="margin:0">{{ isolate.susceptibility_json }}</p>
                }
              }
              @if (selected.isolates.length === 0) {
                <p class="small muted">{{ 'No culture isolate recorded.' | t }}</p>
              }
            </div>
          </div>
          <p class="note" style="margin-top:14px">
            {{ 'A positive culture is a laboratory finding. It does not by itself confirm a healthcare-associated infection.' | t }}
          </p>
        </section>
      }
    </div>
  `,
  styles: [
    `
      .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
        gap: 12px;
        margin-top: 12px;
      }
      .form-actions {
        display: flex;
        align-items: flex-end;
      }
      .pager {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-top: 14px;
        flex-wrap: wrap;
        gap: 10px;
      }
    `,
  ],
})
export class LabsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  readonly auth = inject(AuthService);
  private i18n = inject(I18nService);

  readonly rows = signal<LabRow[]>([]);
  readonly admissions = signal<AdmissionOption[]>([]);
  readonly detail = signal<LabDetail | null>(null);
  readonly meta = signal<Pagination>({ page: 1, per_page: 20, total: 0, pages: 0 });
  readonly loading = signal(false);
  readonly saving = signal(false);
  readonly panel = signal<'none' | 'form' | 'import'>('none');

  search = '';
  status = '';
  csv = '';
  draft = {
    admission_id: '',
    specimen_type: 'blood',
    test_type: 'Blood culture',
    collected_at: '',
    analyte: '',
    value: '',
    unit: '',
    organism: '',
    positive: 'no',
    notes: '',
  };

  readonly badge = badgeClass;
  readonly label = title;

  countText(): string {
    return this.i18n.fill('{n} record(s)', { n: this.meta().total });
  }

  pageText(): string {
    return this.i18n.fill('Page {page} of {pages}', { page: this.meta().page, pages: this.meta().pages || 1 });
  }

  resultText(row: LabRow): string {
    return this.i18n.fill('Positive · {organism}', {
      organism: row.organism || this.i18n.t('organism pending'),
    });
  }

  ngOnInit(): void {
    this.load(1);
    this.loadAdmissions();
  }

  toggle(panel: 'form' | 'import'): void {
    this.panel.set(this.panel() === panel ? 'none' : panel);
  }

  load(page: number): void {
    this.loading.set(true);
    this.api
      .get<{ data: LabRow[]; meta: Pagination }>('/labs', { search: this.search, status: this.status, page, per_page: 20 })
      .subscribe({
        next: (response) => {
          this.rows.set(response.data);
          this.meta.set(response.meta);
          this.loading.set(false);
        },
        error: (error: unknown) => {
          this.loading.set(false);
          this.toast.error(this.api.errorMessage(error));
        },
      });
  }

  inspect(row: LabRow): void {
    this.api.get<LabDetail>(`/labs/${row.id}`).subscribe({
      next: (response) => this.detail.set(response),
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  verify(row: LabRow): void {
    this.api.post(`/labs/${row.id}/status`, { status: 'verified' }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Laboratory record verified.'));
        this.load(this.meta().page);
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  save(): void {
    if (!this.draft.admission_id) {
      this.toast.error(this.i18n.t('Select an admission.'));
      return;
    }
    this.saving.set(true);
    const body = {
      admission_id: Number(this.draft.admission_id),
      specimen_type: this.draft.specimen_type,
      test_type: this.draft.test_type,
      collected_at: this.draft.collected_at ? this.draft.collected_at.replace('T', ' ') : null,
      notes: this.draft.notes,
      is_positive: this.draft.positive === 'yes',
      organism: this.draft.organism,
      results: this.draft.analyte ? [{ analyte: this.draft.analyte, value: this.draft.value, unit: this.draft.unit }] : [],
    };
    this.api.post<{ id: number }>('/labs', body).subscribe({
      next: () => {
        this.saving.set(false);
        this.panel.set('none');
        this.toast.success(this.i18n.t('Laboratory record saved.'));
        this.load(1);
      },
      error: (error: unknown) => {
        this.saving.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  importCsv(): void {
    if (!this.csv.trim()) {
      this.toast.error(this.i18n.t('Paste CSV content first.'));
      return;
    }
    this.saving.set(true);
    this.api.post<{ message: string; errors: string[] }>('/labs/import', { csv: this.csv }).subscribe({
      next: (response) => {
        this.saving.set(false);
        this.toast.success(response.message);
        if (response.errors.length > 0) {
          this.toast.info(this.i18n.fill('{n} row(s) skipped: {msg}', {
            n: response.errors.length,
            msg: response.errors[0],
          }));
        }
        this.csv = '';
        this.panel.set('none');
        this.load(1);
      },
      error: (error: unknown) => {
        this.saving.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  loadCsvSample(): void {
    const admission = this.admissions()[0];
    if (!admission) {
      return;
    }
    this.csv =
      'admission_code,specimen_type,test_type,collected_at,analyte,value,unit,organism,positive\n' +
      `${admission.admission_code},blood,Blood culture,${new Date().toISOString().slice(0, 19).replace('T', ' ')},CRP,35,mg/L,Klebsiella pneumoniae,yes\n`;
  }

  private loadAdmissions(): void {
    this.api.get<{ data: AdmissionOption[] }>('/meta/admissions', { search: '' }).subscribe({
      next: (response) => this.admissions.set(response.data),
      error: () => undefined,
    });
  }
}
