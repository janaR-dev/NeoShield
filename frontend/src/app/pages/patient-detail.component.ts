import { Component, OnInit, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title } from '../core/utils';

interface Admission {
  admission_id: number;
  admission_code: string;
  admitted_at: string;
  discharged_at: string | null;
  status: string;
  reason: string | null;
  patient_id: number;
  patient_code: string;
  sex: string;
  gestational_age_weeks: number;
  birth_weight_g: number;
  birth_date: string;
  unit_name: string;
  nicu_id: number;
  facility_name: string;
}

interface TimelineItem {
  type: string;
  at: string;
  title: string;
  detail: string;
}

@Component({
  selector: 'app-patient-detail',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      @if (admission(); as admission) {
        <div class="page__head">
          <div>
            <a class="small" routerLink="/patients">← {{ 'All admissions' | t }}</a>
            <h1>{{ admission.patient_code }}</h1>
            <p class="page__sub">
              {{ admission.admission_code }} · {{ admission.unit_name }} · {{ admission.facility_name }}
              <span [class]="badge(admission.status)">{{ label(admission.status) | t }}</span>
            </p>
          </div>
          @if (auth.has('patients.write') && admission.status === 'active') {
            <button class="btn btn--ghost" type="button" (click)="discharge()">{{ 'Record discharge' | t }}</button>
          }
        </div>

        <div class="grid grid--sidebar">
          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ 'Admission facts' | t }}</h2>
              <dl class="kv" style="margin-top:12px">
                <dt>{{ 'Gestational age' | t }}</dt><dd>{{ admission.gestational_age_weeks }} {{ 'weeks' | t }}</dd>
                <dt>{{ 'Birth weight' | t }}</dt><dd>{{ admission.birth_weight_g }} {{ 'g' | t }}</dd>
                <dt>{{ 'Sex' | t }}</dt><dd>{{ label(admission.sex) | t }}</dd>
                <dt>{{ 'Birth date' | t }}</dt><dd>{{ admission.birth_date | nsDate }}</dd>
                <dt>{{ 'Admitted' | t }}</dt><dd>{{ admission.admitted_at | nsDate:'datetime' }}</dd>
                <dt>{{ 'Discharged' | t }}</dt><dd>{{ admission.discharged_at ? (admission.discharged_at | nsDate:'datetime') : ('Still admitted' | t) }}</dd>
                <dt>{{ 'Reason' | t }}</dt><dd>{{ admission.reason || ('Not recorded' | t) }}</dd>
              </dl>
            </section>

            <section class="card">
              <div class="card__head">
                <h2>{{ 'Laboratory records' | t }}</h2>
                <a class="small" [routerLink]="['/labs']">{{ 'Laboratory module' | t }} ←</a>
              </div>
              <div class="table-wrap">
                <table class="table">
                  <thead><tr><th>{{ 'Collected' | t }}</th><th>{{ 'Specimen' | t }}</th><th>{{ 'Test' | t }}</th><th>{{ 'Status' | t }}</th></tr></thead>
                  <tbody>
                    @for (lab of labs(); track lab.id) {
                      <tr>
                        <td>{{ lab.collected_at | nsDate:'datetime' }}</td>
                        <td>{{ label(lab.specimen_type) | t }}</td>
                        <td>{{ lab.test_type }}</td>
                        <td><span [class]="badge(lab.status)">{{ label(lab.status) | t }}</span></td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="4" class="table__empty">{{ 'No laboratory records.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>

            <section class="card">
              <h2>{{ 'Clinical observations' | t }}</h2>
              <div class="table-wrap" style="margin-top:10px">
                <table class="table">
                  <thead><tr><th>{{ 'Recorded' | t }}</th><th>{{ 'Temp' | t }}</th><th>{{ 'HR' | t }}</th><th>{{ 'RR' | t }}</th><th>{{ 'Oxygen' | t }}</th><th>{{ 'Note' | t }}</th></tr></thead>
                  <tbody>
                    @for (obs of observations(); track obs.id) {
                      <tr>
                        <td>{{ obs.recorded_at | nsDate:'datetime' }}</td>
                        <td>{{ obs.temperature_c ?? '—' }}</td>
                        <td>{{ obs.heart_rate ?? '—' }}</td>
                        <td>{{ obs.resp_rate ?? '—' }}</td>
                        <td>{{ obs.oxygen_support || '—' }}</td>
                        <td class="small">{{ obs.notes }}</td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="6" class="table__empty">{{ 'No observations recorded.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>
            </section>

            <section class="card">
              <h2>{{ 'Nursing and devices' | t }}</h2>
              <div class="grid grid--2" style="margin-top:12px">
                <div>
                  <h3>{{ 'Devices' | t }}</h3>
                  @for (device of devices(); track device.id) {
                    <p class="small" style="margin:6px 0">
                      <strong>{{ label(device.device_type) | t }}</strong> ·
                      {{ device.started_at | nsDate }} ← {{ device.ended_at ? (device.ended_at | nsDate) : ('in place' | t) }}
                    </p>
                  }
                  @if (devices().length === 0) {
                    <p class="small muted">{{ 'No device records.' | t }}</p>
                  }
                </div>
                <div>
                  <h3>{{ 'Nursing records' | t }}</h3>
                  @for (record of nursing(); track record.id) {
                    <p class="small" style="margin:6px 0">
                      {{ label(record.shift) | t }} {{ 'shift' | t }} · <span [class]="badge(record.document_status)">{{ label(record.document_status) | t }}</span><br />
                      {{ record.care_notes }}
                    </p>
                  }
                  @if (nursing().length === 0) {
                    <p class="small muted">{{ 'No nursing records.' | t }}</p>
                  }
                </div>
              </div>
            </section>
          </div>

          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ 'Surveillance timeline' | t }}</h2>
              <p class="card__hint">{{ 'Raw records, signals and alerts in time order.' | t }}</p>
              <ul class="timeline">
                @for (item of timeline(); track item.at + item.title) {
                  <li>
                    <span class="timeline__dot" [class]="'timeline__dot timeline__dot--' + item.type"></span>
                    <div>
                      <p class="timeline__title">{{ item.title }}</p>
                      <p class="small muted" style="margin:2px 0">{{ item.detail }}</p>
                      <p class="timeline__time">{{ item.at | nsDate:'datetime' }}</p>
                    </div>
                  </li>
                }
                @if (timeline().length === 0) {
                  <p class="empty-state">{{ 'No timeline events.' | t }}</p>
                }
              </ul>
            </section>

            <section class="card">
              <h2>{{ 'Surveillance signals' | t }}</h2>
              @for (event of events(); track event.id) {
                <div class="signal">
                  <p class="small" style="margin:0 0 4px">
                    <span [class]="badge(event.status)">{{ label(event.status) | t }}</span>
                    <strong style="margin-inline-start:6px">{{ event.rule_name }}</strong>
                  </p>
                  <p class="small muted" style="margin:0">{{ event.detected_at | nsDate:'datetime' }}</p>
                </div>
              }
              @if (events().length === 0) {
                <p class="empty-state">{{ 'No surveillance signals for this admission.' | t }}</p>
              }
            </section>

            <section class="card">
              <h2>{{ 'Linked alerts' | t }}</h2>
              @for (alert of alerts(); track alert.id) {
                <a class="alert-link" [routerLink]="['/alerts', alert.id]">
                  <span class="mono small">{{ alert.alert_code }}</span>
                  <span [class]="badge(alert.status)">{{ label(alert.status) | t }}</span>
                </a>
              }
              @if (alerts().length === 0) {
                <p class="empty-state">{{ 'No alerts for this admission.' | t }}</p>
              }
            </section>
          </div>
        </div>
      } @else {
        <p class="empty-state">{{ 'Loading admission…' | t }}</p>
      }
    </div>
  `,
  styles: [
    `
      .timeline {
        list-style: none;
        margin: 14px 0 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 14px;
      }
      .timeline li {
        display: flex;
        gap: 10px;
      }
      .timeline__dot {
        width: 10px;
        height: 10px;
        border-radius: 50%;
        margin-top: 4px;
        background: var(--teal);
        flex: 0 0 auto;
      }
      .timeline__dot--laboratory {
        background: var(--blue);
      }
      .timeline__dot--surveillance {
        background: var(--amber);
      }
      .timeline__dot--incident {
        background: var(--danger);
      }
      .timeline__title {
        margin: 0;
        font-size: 13px;
        font-weight: 600;
      }
      .timeline__time {
        margin: 2px 0 0;
        font-size: 11px;
        color: var(--muted);
      }
      .signal {
        border-bottom: 1px solid var(--line);
        padding: 8px 0;
      }
      .alert-link {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 8px 0;
        border-bottom: 1px solid var(--line);
        text-decoration: none;
      }
    `,
  ],
})
export class PatientDetailComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly admission = signal<Admission | null>(null);
  readonly labs = signal<any[]>([]);
  readonly observations = signal<any[]>([]);
  readonly devices = signal<any[]>([]);
  readonly events = signal<any[]>([]);
  readonly alerts = signal<any[]>([]);
  readonly nursing = signal<any[]>([]);
  readonly timeline = signal<TimelineItem[]>([]);

  readonly badge = badgeClass;
  readonly label = title;

  ngOnInit(): void {
    const id = this.route.snapshot.paramMap.get('id');
    if (!id) {
      return;
    }
    this.api.get<any>(`/patients/${id}`).subscribe({
      next: (response) => {
        this.admission.set(response.admission);
        this.labs.set(response.labs ?? []);
        this.observations.set(response.observations ?? []);
        this.devices.set(response.devices ?? []);
        this.events.set(response.events ?? []);
        this.alerts.set(response.alerts ?? []);
        this.nursing.set(response.nursing ?? []);
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
    this.api.get<{ timeline: TimelineItem[] }>(`/patients/${id}/timeline`).subscribe({
      next: (response) => this.timeline.set(response.timeline),
      error: () => undefined,
    });
  }

  discharge(): void {
    const admission = this.admission();
    if (!admission) {
      return;
    }
    if (!confirm(this.i18n.fill('Record discharge for {name}? Open devices will be ended.', { name: admission.patient_code }))) {
      return;
    }
    this.api.put(`/patients/${admission.admission_id}`, { status: 'discharged' }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Discharge recorded.'));
        this.admission.set({ ...admission, status: 'discharged', discharged_at: new Date().toISOString() });
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }
}
