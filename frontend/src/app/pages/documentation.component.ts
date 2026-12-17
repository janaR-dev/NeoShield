import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { Unit } from '../core/models';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title } from '../core/utils';

interface AdmissionOption {
  id: number;
  admission_code: string;
  patient_code: string;
  nicu_id: number;
}

@Component({
  selector: 'app-documentation',
  standalone: true,
  imports: [FormsModule, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Clinical documentation' | t }}</h1>
          <p class="page__sub">
            {{ 'Observations, nursing care, incidents and shift handover. Every entry records who documented it and when.' | t }}
          </p>
        </div>
      </div>

      <div class="tabs">
        <button class="tab" [class.tab--active]="tab() === 'observations'" (click)="tab.set('observations')">{{ 'Observations' | t }}</button>
        <button class="tab" [class.tab--active]="tab() === 'nursing'" (click)="tab.set('nursing')">{{ 'Nursing records' | t }}</button>
        <button class="tab" [class.tab--active]="tab() === 'incidents'" (click)="tab.set('incidents')">{{ 'Incident reports' | t }}</button>
        <button class="tab" [class.tab--active]="tab() === 'handover'" (click)="tab.set('handover')">{{ 'Handover' | t }}</button>
      </div>

      @if (tab() === 'observations') {
        <div class="grid grid--sidebar">
          <section class="card">
            <h2>{{ 'Recent observations' | t }}</h2>
            <div class="table-wrap" style="margin-top:10px">
              <table class="table">
                <thead><tr><th>{{ 'Recorded' | t }}</th><th>{{ 'Temp' | t }}</th><th>{{ 'HR' | t }}</th><th>{{ 'RR' | t }}</th><th>{{ 'Oxygen' | t }}</th><th>{{ 'Note' | t }}</th></tr></thead>
                <tbody>
                  @for (row of observations(); track row.id) {
                    <tr>
                      <td>{{ row.recorded_at | nsDate:'datetime' }}</td>
                      <td>{{ row.temperature_c ?? '—' }}</td>
                      <td>{{ row.heart_rate ?? '—' }}</td>
                      <td>{{ row.resp_rate ?? '—' }}</td>
                      <td>{{ row.oxygen_support || '—' }}</td>
                      <td class="small">{{ row.notes }}</td>
                    </tr>
                    }
                    @empty {
                      <tr><td colspan="6" class="table__empty">{{ 'No observations recorded.' | t }}</td></tr>
                    }
                </tbody>
              </table>
            </div>
          </section>
          @if (auth.has('observations.write')) {
            <section class="card">
              <h2>{{ 'Record an observation' | t }}</h2>
              <form class="stack" (ngSubmit)="saveObservation()">
                <label class="field">
                  {{ 'Admission' | t }}
                  <select class="select" name="obsAdmission" [(ngModel)]="observation.admission_id" required>
                    <option value="">{{ 'Select admission' | t }}</option>
                    @for (admission of admissions(); track admission.id) {
                      <option [value]="admission.id">{{ admission.patient_code }}</option>
                    }
                  </select>
                </label>
                <label class="field">{{ 'Temperature (°C)' | t }}<input class="input" type="number" step="0.1" name="temp" [(ngModel)]="observation.temperature_c" /></label>
                <label class="field">{{ 'Heart rate' | t }}<input class="input" type="number" name="hr" [(ngModel)]="observation.heart_rate" /></label>
                <label class="field">{{ 'Respiratory rate' | t }}<input class="input" type="number" name="rr" [(ngModel)]="observation.resp_rate" /></label>
                <label class="field">{{ 'FiO2 (%)' | t }}<input class="input" type="number" min="21" max="100" step="1" name="fio2" [(ngModel)]="observation.fio2" /></label>
                <label class="field">{{ 'Mean airway pressure (cmH2O)' | t }}<input class="input" type="number" min="0" max="40" step="0.1" name="map" [(ngModel)]="observation.map_cmh2" /></label>
                <label class="field">{{ 'Oxygen support' | t }}<select class="select" name="oxygen" [(ngModel)]="observation.oxygen_support">
                  <option value="none">{{ 'None' | t }}</option><option value="nasal cannula">{{ 'Nasal cannula' | t }}</option><option value="CPAP">{{ 'CPAP' | t }}</option><option value="ventilator">{{ 'Ventilator' | t }}</option>
                </select></label>
                <label class="field">{{ 'Notes' | t }}<textarea class="textarea" name="obsNotes" [(ngModel)]="observation.notes"></textarea></label>
                <button class="btn" type="submit" [disabled]="saving()">{{ 'Save observation' | t }}</button>
              </form>
            </section>
          }
        </div>
      }

      @if (tab() === 'nursing') {
        <div class="grid grid--sidebar">
          <section class="card">
            <h2>{{ 'Nursing records' | t }}</h2>
            <div class="table-wrap">
            <table class="table table--stack" style="margin-top:10px">
              <thead><tr><th>{{ 'Recorded' | t }}</th><th>{{ 'Patient' | t }}</th><th>{{ 'Shift' | t }}</th><th>{{ 'Device' | t }}</th><th>{{ 'Status' | t }}</th><th>{{ 'Note' | t }}</th></tr></thead>
              <tbody>
                @for (row of nursing(); track row.id) {
                  <tr>
                    <td [attr.data-label]="'Recorded' | t">{{ row.recorded_at | nsDate:'datetime' }}</td>
                    <td class="mono" [attr.data-label]="'Patient' | t">{{ row.patient_code }}</td>
                    <td [attr.data-label]="'Shift' | t">{{ label(row.shift) | t }}</td>
                    <td [attr.data-label]="'Device' | t">{{ row.device_present ? (label(row.device_type) | t) : '—' }}</td>
                    <td [attr.data-label]="'Status' | t"><span [class]="badge(row.document_status)">{{ label(row.document_status) | t }}</span></td>
                    <td class="small" [attr.data-label]="'Note' | t">{{ row.care_notes }}</td>
                  </tr>
                }
                @empty {
                  <tr><td colspan="6" class="table__empty">{{ 'No nursing records.' | t }}</td></tr>
                }
              </tbody>
            </table>
            </div>
          </section>
          @if (auth.has('observations.write')) {
            <section class="card">
              <h2>{{ 'Add a nursing record' | t }}</h2>
              <form class="stack" (ngSubmit)="saveNursing()">
                <label class="field">{{ 'Admission' | t }}
                  <select class="select" name="nAdmission" [(ngModel)]="nursingDraft.admission_id" required>
                    <option value="">{{ 'Select admission' | t }}</option>
                    @for (admission of admissions(); track admission.id) {
                      <option [value]="admission.id">{{ admission.patient_code }}</option>
                    }
                  </select>
                </label>
                <label class="field">{{ 'Shift' | t }}<select class="select" name="shift" [(ngModel)]="nursingDraft.shift">
                  <option value="day">{{ 'Day' | t }}</option><option value="evening">{{ 'Evening' | t }}</option><option value="night">{{ 'Night' | t }}</option>
                </select></label>
                <label class="field">{{ 'Care notes' | t }}<textarea class="textarea" name="care" [(ngModel)]="nursingDraft.care_notes"></textarea></label>
                <label class="field">{{ 'Device in place' | t }}<select class="select" name="device" [(ngModel)]="nursingDraft.device_type">
                  <option value="">{{ 'None' | t }}</option><option value="central_line">{{ 'Central line' | t }}</option><option value="peripheral_line">{{ 'Peripheral line' | t }}</option>
                  <option value="ventilator">{{ 'Ventilator' | t }}</option><option value="urinary_catheter">{{ 'Urinary catheter' | t }}</option>
                </select></label>
                <label class="field">{{ 'Documentation status' | t }}<select class="select" name="docStatus" [(ngModel)]="nursingDraft.document_status">
                  <option value="complete">{{ 'Complete' | t }}</option><option value="pending_review">{{ 'Pending review' | t }}</option><option value="incomplete">{{ 'Incomplete' | t }}</option>
                </select></label>
                <button class="btn" type="submit" [disabled]="saving()">{{ 'Save nursing record' | t }}</button>
              </form>
            </section>
          }
        </div>
      }

      @if (tab() === 'incidents') {
        <div class="grid grid--sidebar">
          <section class="card">
            <h2>{{ 'Incident reports' | t }}</h2>
            <div class="table-wrap">
            <table class="table table--stack" style="margin-top:10px">
              <thead><tr><th>{{ 'Reported' | t }}</th><th>{{ 'Unit' | t }}</th><th>{{ 'Category' | t }}</th><th>{{ 'Severity' | t }}</th><th>{{ 'Status' | t }}</th><th>{{ 'Description' | t }}</th></tr></thead>
              <tbody>
                @for (row of incidents(); track row.id) {
                  <tr>
                    <td [attr.data-label]="'Reported' | t">{{ row.reported_at | nsDate:'datetime' }}</td>
                    <td [attr.data-label]="'Unit' | t">{{ row.unit_name }}</td>
                    <td [attr.data-label]="'Category' | t">{{ label(row.category) | t }}</td>
                    <td [attr.data-label]="'Severity' | t"><span [class]="badge(row.severity)">{{ label(row.severity) | t }}</span></td>
                    <td [attr.data-label]="'Status' | t"><span [class]="badge(row.status)">{{ label(row.status) | t }}</span></td>
                    <td class="small" [attr.data-label]="'Description' | t">{{ row.description }}</td>
                  </tr>
                }
                @empty {
                  <tr><td colspan="6" class="table__empty">{{ 'No incidents reported.' | t }}</td></tr>
                }
              </tbody>
            </table>
            </div>
          </section>
          @if (auth.has('observations.write')) {
            <section class="card">
              <h2>{{ 'Submit an incident report' | t }}</h2>
              <form class="stack" (ngSubmit)="saveIncident()">
                <label class="field">{{ 'NICU unit' | t }}
                  <select class="select" name="unit" [(ngModel)]="incident.nicu_id" required>
                    <option value="">{{ 'Select unit' | t }}</option>
                    @for (unit of units(); track unit.id) {
                      <option [value]="unit.id">{{ unit.name }}</option>
                    }
                  </select>
                </label>
                <label class="field">{{ 'Category' | t }}
                  <select class="select" name="category" [(ngModel)]="incident.category">
                    <option value="hand_hygiene">{{ 'Hand hygiene' | t }}</option>
                    <option value="device_issue">{{ 'Device issue' | t }}</option>
                    <option value="medication_error">{{ 'Medication error' | t }}</option>
                    <option value="documentation_gap">{{ 'Documentation gap' | t }}</option>
                    <option value="equipment_failure">{{ 'Equipment failure' | t }}</option>
                  </select>
                </label>
                <label class="field">{{ 'Severity' | t }}<select class="select" name="severity" [(ngModel)]="incident.severity">
                  <option value="low">{{ 'Low' | t }}</option><option value="moderate">{{ 'Moderate' | t }}</option><option value="high">{{ 'High' | t }}</option>
                </select></label>
                <label class="field">{{ 'Description' | t }}<textarea class="textarea" name="description" [(ngModel)]="incident.description" required></textarea></label>
                <button class="btn" type="submit" [disabled]="saving()">{{ 'Submit report' | t }}</button>
              </form>
            </section>
          }
        </div>
      }

      @if (tab() === 'handover') {
        <div class="grid grid--sidebar">
          <section class="card">
            <h2>{{ 'Shift handovers' | t }}</h2>
            @for (row of handovers(); track row.id) {
              <div class="handover">
                <p class="small" style="margin:0 0 4px"><strong>{{ row.unit_name }}</strong> · {{ row.shift_date | nsDate }}</p>
                <p class="small" style="margin:0">{{ row.summary }}</p>
                @if (row.tasks_pending) {
                  <p class="small muted" style="margin:4px 0 0">{{ pendingText(row.tasks_pending) }}</p>
                }
              </div>
            }
            @if (handovers().length === 0) {
              <p class="empty-state">{{ 'No handover records.' | t }}</p>
            }
          </section>
          @if (auth.has('observations.write')) {
            <section class="card">
              <h2>{{ 'Record a handover' | t }}</h2>
              <form class="stack" (ngSubmit)="saveHandover()">
                <label class="field">{{ 'NICU unit' | t }}
                  <select class="select" name="hUnit" [(ngModel)]="handover.nicu_id" required>
                    <option value="">{{ 'Select unit' | t }}</option>
                    @for (unit of units(); track unit.id) {
                      <option [value]="unit.id">{{ unit.name }}</option>
                    }
                  </select>
                </label>
                <label class="field">{{ 'Summary' | t }}<textarea class="textarea" name="summary" [(ngModel)]="handover.summary" required></textarea></label>
                <label class="field">{{ 'Pending tasks' | t }}<textarea class="textarea" name="tasks" [(ngModel)]="handover.tasks_pending"></textarea></label>
                <button class="btn" type="submit" [disabled]="saving()">{{ 'Save handover' | t }}</button>
              </form>
            </section>
          }
        </div>
      }
    </div>
  `,
  styles: [
    `
      .stack {
        display: flex;
        flex-direction: column;
        gap: 10px;
        margin-top: 12px;
      }
      .handover {
        border-bottom: 1px solid var(--line);
        padding: 10px 0;
      }
    `,
  ],
})
export class DocumentationComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly tab = signal<'observations' | 'nursing' | 'incidents' | 'handover'>('observations');
  readonly observations = signal<any[]>([]);
  readonly nursing = signal<any[]>([]);
  readonly incidents = signal<any[]>([]);
  readonly handovers = signal<any[]>([]);
  readonly admissions = signal<AdmissionOption[]>([]);
  readonly units = signal<Unit[]>([]);
  readonly saving = signal(false);

  observation = {
    admission_id: '',
    temperature_c: null as number | null,
    heart_rate: null as number | null,
    resp_rate: null as number | null,
    oxygen_support: 'none',
    fio2: null as number | null,
    map_cmh2: null as number | null,
    notes: '',
  };
  nursingDraft = { admission_id: '', shift: 'day', care_notes: '', device_type: '', document_status: 'complete' };
  incident = { nicu_id: '', category: 'hand_hygiene', severity: 'moderate', description: '' };
  handover = { nicu_id: '', summary: '', tasks_pending: '' };

  readonly badge = badgeClass;
  readonly label = title;

  pendingText(tasks: string): string {
    return this.i18n.fill('Pending: {tasks}', { tasks });
  }

  ngOnInit(): void {
    this.refresh();
    this.api.get<{ data: AdmissionOption[] }>('/meta/admissions', { search: '' }).subscribe({
      next: (response) => this.admissions.set(response.data),
      error: () => undefined,
    });
    this.api.get<{ data: Unit[] }>('/meta/units').subscribe({
      next: (response) => this.units.set(response.data),
      error: () => undefined,
    });
  }

  saveObservation(): void {
    if (!this.observation.admission_id) {
      this.toast.error(this.i18n.t('Select an admission.'));
      return;
    }
    this.saving.set(true);
    this.api.post('/observations', { ...this.observation, admission_id: Number(this.observation.admission_id) }).subscribe({
      next: () => {
        this.saving.set(false);
        this.toast.success(this.i18n.t('Observation recorded.'));
        this.observation = {
          admission_id: '',
          temperature_c: null,
          heart_rate: null,
          resp_rate: null,
          oxygen_support: 'none',
          fio2: null,
          map_cmh2: null,
          notes: '',
        };
        this.refresh();
      },
      error: (error: unknown) => this.fail(error),
    });
  }

  saveNursing(): void {
    if (!this.nursingDraft.admission_id) {
      this.toast.error(this.i18n.t('Select an admission.'));
      return;
    }
    this.saving.set(true);
    this.api
      .post('/nursing', {
        ...this.nursingDraft,
        admission_id: Number(this.nursingDraft.admission_id),
        device_present: this.nursingDraft.device_type !== '',
      })
      .subscribe({
        next: () => {
          this.saving.set(false);
          this.toast.success(this.i18n.t('Nursing record saved.'));
          this.nursingDraft = { admission_id: '', shift: 'day', care_notes: '', device_type: '', document_status: 'complete' };
          this.refresh();
        },
        error: (error: unknown) => this.fail(error),
      });
  }

  saveIncident(): void {
    if (!this.incident.nicu_id) {
      this.toast.error(this.i18n.t('Select a NICU unit.'));
      return;
    }
    this.saving.set(true);
    this.api.post('/incidents', { ...this.incident, nicu_id: Number(this.incident.nicu_id) }).subscribe({
      next: () => {
        this.saving.set(false);
        this.toast.success(this.i18n.t('Incident report submitted.'));
        this.incident = { nicu_id: '', category: 'hand_hygiene', severity: 'moderate', description: '' };
        this.refresh();
      },
      error: (error: unknown) => this.fail(error),
    });
  }

  saveHandover(): void {
    if (!this.handover.nicu_id) {
      this.toast.error(this.i18n.t('Select a NICU unit.'));
      return;
    }
    this.saving.set(true);
    this.api.post('/handovers', { ...this.handover, nicu_id: Number(this.handover.nicu_id) }).subscribe({
      next: () => {
        this.saving.set(false);
        this.toast.success(this.i18n.t('Handover recorded.'));
        this.handover = { nicu_id: '', summary: '', tasks_pending: '' };
        this.refresh();
      },
      error: (error: unknown) => this.fail(error),
    });
  }

  private refresh(): void {
    this.api.get<{ data: any[] }>('/observations').subscribe({ next: (r) => this.observations.set(r.data), error: () => undefined });
    this.api.get<{ data: any[] }>('/nursing').subscribe({ next: (r) => this.nursing.set(r.data), error: () => undefined });
    this.api.get<{ data: any[] }>('/incidents').subscribe({ next: (r) => this.incidents.set(r.data), error: () => undefined });
    this.api.get<{ data: any[] }>('/handovers').subscribe({ next: (r) => this.handovers.set(r.data), error: () => undefined });
  }

  private fail(error: unknown): void {
    this.saving.set(false);
    this.toast.error(this.api.errorMessage(error));
  }
}
