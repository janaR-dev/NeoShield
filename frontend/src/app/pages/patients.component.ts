import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { Pagination, Unit } from '../core/models';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title } from '../core/utils';

interface PatientRow {
  admission_id: number;
  admission_code: string;
  admitted_at: string;
  discharged_at: string | null;
  status: string;
  patient_id: number;
  patient_code: string;
  sex: string;
  gestational_age_weeks: number;
  birth_weight_g: number;
  unit_name: string;
  facility_name: string;
}

@Component({
  selector: 'app-patients',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Neonatal admissions' | t }}</h1>
          <p class="page__sub">
            {{ 'Registry of synthetic neonatal admissions. Records use internal codes only; no names, addresses or national identifiers are stored.' | t }}
          </p>
        </div>
        @if (auth.has('patients.write')) {
          <button class="btn" type="button" (click)="formOpen.set(!formOpen())">
            {{ (formOpen() ? 'Close form' : 'New admission') | t }}
          </button>
        }
      </div>

      @if (formOpen()) {
        <section class="card">
          <h2>{{ 'Register a new admission' | t }}</h2>
          <p class="card__hint">{{ 'Synthetic data only. Gestational age 20-45 weeks, birth weight 300-7000 g.' | t }}</p>
          <form class="form-grid" (ngSubmit)="create()">
            <label class="field">
              {{ 'NICU unit' | t }}
              <select class="select" name="nicu_id" [(ngModel)]="draft.nicu_id" required>
                <option value="">{{ 'Select a unit' | t }}</option>
                @for (unit of units(); track unit.id) {
                  <option [value]="unit.id">{{ unit.facility_name }} · {{ unit.name }}</option>
                }
              </select>
            </label>
            <label class="field">
              {{ 'Sex' | t }}
              <select class="select" name="sex" [(ngModel)]="draft.sex">
                <option value="female">{{ 'Female' | t }}</option>
                <option value="male">{{ 'Male' | t }}</option>
                <option value="unknown">{{ 'Unknown' | t }}</option>
              </select>
            </label>
            <label class="field">
              {{ 'Gestational age (weeks)' | t }}
              <input class="input" type="number" step="0.1" min="20" max="45" name="ga" [(ngModel)]="draft.gestational_age_weeks" required />
            </label>
            <label class="field">
              {{ 'Birth weight (g)' | t }}
              <input class="input" type="number" min="300" max="7000" name="weight" [(ngModel)]="draft.birth_weight_g" required />
            </label>
            <label class="field">
              {{ 'Admitted at' | t }}
              <input class="input" type="datetime-local" name="admitted_at" [(ngModel)]="draft.admitted_at" />
            </label>
            <label class="field">
              {{ 'Admission reason' | t }}
              <input class="input" type="text" name="reason" [(ngModel)]="draft.reason" [placeholder]="'e.g. suspected sepsis' | t" />
            </label>
            <div class="form-actions">
              <button class="btn" type="submit" [disabled]="saving()">{{ (saving() ? 'Saving…' : 'Create admission') | t }}</button>
            </div>
          </form>
        </section>
      }

      <section class="card">
        <div class="toolbar">
          <label class="field" style="min-width:220px">
            {{ 'Search' | t }}
            <input class="input" type="search" [(ngModel)]="search" (keyup.enter)="load(1)" [placeholder]="'Patient or admission code' | t" />
          </label>
          <label class="field">
            {{ 'Status' | t }}
            <select class="select" [(ngModel)]="status" (change)="load(1)">
              <option value="">{{ 'All statuses' | t }}</option>
              <option value="active">{{ 'Active' | t }}</option>
              <option value="discharged">{{ 'Discharged' | t }}</option>
              <option value="transferred">{{ 'Transferred' | t }}</option>
            </select>
          </label>
          <label class="field">
            {{ 'NICU unit' | t }}
            <select class="select" [(ngModel)]="nicuId" (change)="load(1)">
              <option value="">{{ 'All units' | t }}</option>
              @for (unit of units(); track unit.id) {
                <option [value]="unit.id">{{ unit.name }}</option>
              }
            </select>
          </label>
          <button class="btn btn--ghost" type="button" (click)="load(1)">{{ 'Apply' | t }}</button>
          @if (loading()) {
            <span class="loading"><span class="spinner"></span>{{ 'Loading…' | t }}</span>
          }
        </div>

        <div class="table-wrap" style="margin-top:14px">
          <table class="table table--clickable">
            <thead>
              <tr>
                <th>{{ 'Patient' | t }}</th>
                <th>{{ 'Admission' | t }}</th>
                <th>{{ 'Unit' | t }}</th>
                <th>{{ 'Gestation' | t }}</th>
                <th>{{ 'Birth weight' | t }}</th>
                <th>{{ 'Admitted' | t }}</th>
                <th>{{ 'Status' | t }}</th>
              </tr>
            </thead>
            <tbody>
              @for (row of rows(); track row.admission_id) {
                <tr [routerLink]="['/patients', row.admission_id]">
                  <td class="mono">{{ row.patient_code }}</td>
                  <td class="mono">{{ row.admission_code }}</td>
                  <td>{{ row.unit_name }}</td>
                  <td>{{ row.gestational_age_weeks }} {{ 'w' | t }}</td>
                  <td>{{ row.birth_weight_g }} {{ 'g' | t }}</td>
                  <td>{{ row.admitted_at | nsDate }}</td>
                  <td><span [class]="badge(row.status)">{{ label(row.status) | t }}</span></td>
                </tr>
              } @empty {
                <tr><td colspan="7" class="table__empty">{{ 'No admissions match these filters.' | t }}</td></tr>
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
    </div>
  `,
  styles: [
    `
      .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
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
      tr[routerLink] {
        cursor: pointer;
      }
    `,
  ],
})
export class PatientsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  readonly auth = inject(AuthService);
  private i18n = inject(I18nService);

  readonly rows = signal<PatientRow[]>([]);
  readonly units = signal<Unit[]>([]);
  readonly meta = signal<Pagination>({ page: 1, per_page: 20, total: 0, pages: 0 });
  readonly loading = signal(false);
  readonly saving = signal(false);
  readonly formOpen = signal(false);

  search = '';
  status = '';
  nicuId = '';
  draft = {
    nicu_id: '',
    sex: 'female',
    gestational_age_weeks: 34,
    birth_weight_g: 2100,
    admitted_at: '',
    reason: '',
  };

  readonly badge = badgeClass;
  readonly label = title;

  countText(): string {
    return this.i18n.fill('{n} admission(s)', { n: this.meta().total });
  }

  pageText(): string {
    return this.i18n.fill('Page {page} of {pages}', { page: this.meta().page, pages: this.meta().pages || 1 });
  }

  ngOnInit(): void {
    this.api.get<{ data: Unit[] }>('/meta/units').subscribe({
      next: (response) => this.units.set(response.data),
      error: () => undefined,
    });
    this.load(1);
  }

  load(page: number): void {
    this.loading.set(true);
    this.api
      .get<{ data: PatientRow[]; meta: Pagination }>('/patients', {
        search: this.search,
        status: this.status,
        nicu_id: this.nicuId,
        page,
        per_page: 20,
      })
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

  create(): void {
    if (!this.draft.nicu_id) {
      this.toast.error(this.i18n.t('Select a NICU unit.'));
      return;
    }
    this.saving.set(true);
    const body = {
      nicu_id: Number(this.draft.nicu_id),
      sex: this.draft.sex,
      gestational_age_weeks: Number(this.draft.gestational_age_weeks),
      birth_weight_g: Number(this.draft.birth_weight_g),
      admitted_at: this.draft.admitted_at ? this.draft.admitted_at.replace('T', ' ') : null,
      reason: this.draft.reason,
    };
    this.api.post<{ data: { patient_code: string } }>('/patients', body).subscribe({
      next: (response) => {
        this.saving.set(false);
        this.formOpen.set(false);
        this.toast.success(this.i18n.fill('Admission created for {code}.', { code: response.data.patient_code }));
        this.load(1);
      },
      error: (error: unknown) => {
        this.saving.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }
}
