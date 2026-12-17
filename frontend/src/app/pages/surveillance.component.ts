import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { DataPoint, SeriesPoint } from '../core/models';
import { LineChartComponent } from '../shared/line-chart.component';
import { BarChartComponent } from '../shared/bar-chart.component';
import { DonutChartComponent } from '../shared/donut-chart.component';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, fmtDate, title, today, daysAgo } from '../core/utils';

interface UnitIndicator {
  unit: string;
  unit_code: string;
  facility: string;
  positive_culture_admissions: number;
  patient_days: number;
  positive_culture_rate_per_1000_patient_days: number | null;
  central_line_days: number;
  central_line_utilization_pct: number | null;
  ventilator_days: number;
  verified_events: number;
  event_total: number;
  review_completion_pct: number | null;
}

interface Overview {
  range: { from: string; to: string };
  units: UnitIndicator[];
  period_comparison: {
    current: { from: string; to: string; positive_admissions: number; patient_days: number; rate_per_1000_patient_days: number | null };
    previous: { from: string; to: string; positive_admissions: number; patient_days: number; rate_per_1000_patient_days: number | null };
  };
  methodology: string[];
  events_by_category: DataPoint[];
  events_by_status: DataPoint[];
  weekly_series: { week_start: string; positive_culture_rate_per_1000: number | null; surveillance_events: number; patient_days: number }[];
}

interface Rule {
  id: number;
  code: string;
  name: string;
  category: string;
  rule_type: string;
  description: string;
  config_json: string;
  severity: string;
  is_active: number;
  version: number;
}

interface EventRow {
  id: number;
  event_type: string;
  rule_code: string;
  rule_name: string;
  category: string;
  detected_at: string;
  status: string;
  patient_code: string | null;
  unit_name: string;
  basis_json: string;
}

@Component({
  selector: 'app-surveillance',
  standalone: true,
  imports: [FormsModule, TranslatePipe, DateTextPipe, LineChartComponent, BarChartComponent, DonutChartComponent],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Surveillance engine' | t }}</h1>
          <p class="page__sub">
            {{ 'Configurable rules read raw records and create signals for review. Rates use patient-days and device-days. A signal is not an infection.' | t }}
          </p>
        </div>
        <div class="btn-row">
          @if (auth.has('surveillance.run')) {
            <button class="btn" type="button" (click)="run()" [disabled]="running()">
              {{ (running() ? 'Running…' : 'Run rules now') | t }}
            </button>
          }
        </div>
      </div>

      <div class="toolbar card">
        <label class="field">{{ 'From' | t }}<input class="input" type="date" [(ngModel)]="from" (change)="loadOverview()" /></label>
        <label class="field">{{ 'To' | t }}<input class="input" type="date" [(ngModel)]="to" (change)="loadOverview()" /></label>
        <button class="btn btn--ghost" type="button" (click)="resetFilters()">{{ 'Reset' | t }}</button>
        @if (loading()) {
          <span class="loading"><span class="spinner"></span>{{ 'Loading…' | t }}</span>
        }
      </div>

      <div class="tabs">
        <button class="tab" [class.tab--active]="tab() === 'indicators'" (click)="tab.set('indicators')">{{ 'Indicators' | t }}</button>
        <button class="tab" [class.tab--active]="tab() === 'events'" (click)="tab.set('events')">{{ 'Events' | t }}</button>
        <button class="tab" [class.tab--active]="tab() === 'rules'" (click)="tab.set('rules')">{{ 'Rules' | t }}</button>
      </div>

      @if (tab() === 'indicators') {
        @if (overview(); as data) {
          <div class="grid grid--2">
            <section class="card">
              <h2>{{ 'Weekly positive culture rate' | t }}</h2>
              <p class="card__hint">{{ 'Per 1000 patient-days. Weeks without a denominator show no value.' | t }}</p>
              <app-line-chart [series]="weeklySeries(data.weekly_series)" [caption]="'Weekly positive culture rate' | t" />
            </section>
            <section class="card">
              <h2>{{ 'Period comparison' | t }}</h2>
              <p class="card__hint">{{ 'Current period against the period before it.' | t }}</p>
              <table class="table">
                <thead><tr><th>{{ 'Measure' | t }}</th><th>{{ 'Current' | t }}</th><th>{{ 'Previous' | t }}</th></tr></thead>
                <tbody>
                  <tr>
                    <td>{{ 'Period' | t }}</td>
                    <td class="small">{{ data.period_comparison.current.from | nsDate }} → {{ data.period_comparison.current.to | nsDate }}</td>
                    <td class="small">{{ data.period_comparison.previous.from | nsDate }} → {{ data.period_comparison.previous.to | nsDate }}</td>
                  </tr>
                  <tr>
                    <td>{{ 'Positive-culture admissions' | t }}</td>
                    <td>{{ data.period_comparison.current.positive_admissions }}</td>
                    <td>{{ data.period_comparison.previous.positive_admissions }}</td>
                  </tr>
                  <tr>
                    <td>{{ 'Patient-days' | t }}</td>
                    <td>{{ data.period_comparison.current.patient_days }}</td>
                    <td>{{ data.period_comparison.previous.patient_days }}</td>
                  </tr>
                  <tr>
                    <td>{{ 'Rate /1000 patient-days' | t }}</td>
                    <td>{{ data.period_comparison.current.rate_per_1000_patient_days ?? 'n/a' }}</td>
                    <td>{{ data.period_comparison.previous.rate_per_1000_patient_days ?? 'n/a' }}</td>
                  </tr>
                </tbody>
              </table>
              <p class="note" style="margin-top:12px">
                {{ 'A rate is only shown when the denominator exists. A missing denominator is a data-quality finding, not a zero.' | t }}
              </p>
            </section>
          </div>

          <div class="grid grid--3">
            <section class="card">
              <h2>{{ 'Signals by status' | t }}</h2>
              <app-donut-chart [data]="data.events_by_status" [caption]="'Signals by status' | t" />
            </section>
            <section class="card">
              <h2>{{ 'Events by type' | t }}</h2>
              <app-bar-chart [data]="data.events_by_category" />
            </section>
            <section class="card">
              <h2>{{ 'Methodology' | t }}</h2>
              <ul class="method">
                @for (line of data.methodology; track line) {
                  <li>{{ line }}</li>
                }
              </ul>
            </section>
          </div>

          <section class="card">
            <div class="card__head">
              <h2>{{ 'Unit indicators' | t }}</h2>
              <span class="small muted">{{ periodText(data.range.from, data.range.to) }}</span>
            </div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th>{{ 'Unit' | t }}</th>
                    <th>{{ 'Positive-culture admissions' | t }}</th>
                    <th>{{ 'Patient-days' | t }}</th>
                    <th>{{ 'Rate /1000 patient-days' | t }}</th>
                    <th>{{ 'Central-line days' | t }}</th>
                    <th>{{ 'Line utilisation' | t }}</th>
                    <th>{{ 'Signals' | t }}</th>
                    <th>{{ 'Review completion' | t }}</th>
                  </tr>
                </thead>
                <tbody>
                  @for (unit of data.units; track unit.unit_code) {
                    <tr>
                      <td><strong>{{ unit.unit }}</strong><br /><span class="small muted">{{ unit.facility }}</span></td>
                      <td>{{ unit.positive_culture_admissions }}</td>
                      <td>{{ unit.patient_days }}</td>
                      <td>{{ unit.positive_culture_rate_per_1000_patient_days ?? 'n/a' }}</td>
                      <td>{{ unit.central_line_days }}</td>
                      <td>{{ unit.central_line_utilization_pct ?? 'n/a' }}%</td>
                      <td>{{ unit.event_total }}</td>
                      <td>{{ unit.review_completion_pct ?? 'n/a' }}%</td>
                    </tr>
                  }
                </tbody>
              </table>
            </div>
          </section>
        }
      }

      @if (tab() === 'events') {
        <section class="card">
          <div class="toolbar">
            <label class="field">{{ 'Status' | t }}
              <select class="select" [(ngModel)]="eventStatus" (change)="loadEvents()">
                <option value="">{{ 'All statuses' | t }}</option>
                <option value="signal">{{ 'Signal' | t }}</option>
                <option value="verified">{{ 'Verified' | t }}</option>
                <option value="dismissed">{{ 'Dismissed' | t }}</option>
              </select>
            </label>
            <button class="btn btn--ghost" type="button" (click)="loadEvents()">{{ 'Apply' | t }}</button>
          </div>

          <div class="table-wrap" style="margin-top:14px">
            <table class="table">
              <thead><tr><th>{{ 'Detected' | t }}</th><th>{{ 'Rule' | t }}</th><th>{{ 'Patient' | t }}</th><th>{{ 'Unit' | t }}</th><th>{{ 'Status' | t }}</th><th>{{ 'Basis' | t }}</th><th>{{ 'Review' | t }}</th></tr></thead>
              <tbody>
                @for (event of events(); track event.id) {
                  <tr>
                    <td>{{ event.detected_at | nsDate:'datetime' }}</td>
                    <td>
                      <strong class="small">{{ event.rule_name }}</strong><br />
                      <span class="mono small muted">{{ event.rule_code }}</span>
                    </td>
                    <td class="mono">{{ event.patient_code || ('Unit level' | t) }}</td>
                    <td>{{ event.unit_name }}</td>
                    <td><span [class]="badge(event.status)">{{ label(event.status) | t }}</span></td>
                    <td class="mono small" style="max-width:240px; overflow:hidden; text-overflow:ellipsis">{{ event.basis_json }}</td>
                    <td>
                      @if (auth.has('alerts.review') && event.status === 'signal') {
                        <div class="btn-row">
                          <button class="btn btn--sm" type="button" (click)="review(event, 'verify')">{{ 'Verify' | t }}</button>
                          <button class="btn btn--ghost btn--sm" type="button" (click)="review(event, 'dismiss')">{{ 'Dismiss' | t }}</button>
                        </div>
                      }
                    </td>
                  </tr>
                }
                @empty {
                  <tr><td colspan="7" class="table__empty">{{ 'No surveillance events match this filter.' | t }}</td></tr>
                }
              </tbody>
            </table>
          </div>
        </section>
      }

      @if (tab() === 'rules') {
        <div class="grid grid--2">
          @for (rule of rules(); track rule.id) {
            <section class="card">
              <div class="card__head">
                <div>
                  <h2>{{ rule.name }}</h2>
                  <p class="card__hint">{{ rule.description }}</p>
                </div>
                <span [class]="rule.is_active ? 'badge badge--good' : 'badge badge--muted'">
                  {{ (rule.is_active ? 'Active' : 'Inactive') | t }}
                </span>
              </div>
              <p class="small muted">
                <span class="mono">{{ rule.code }}</span> · {{ label(rule.category) | t }} · {{ ruleType(rule) }}
              </p>
              @if (auth.has('surveillance.configure')) {
                <label class="field" style="margin-top:8px">
                  {{ 'Configuration (JSON)' | t }}
                  <textarea class="textarea mono" [(ngModel)]="rule.config_json"></textarea>
                </label>
                <div class="btn-row">
                  <button class="btn btn--sm" type="button" (click)="saveRule(rule)">{{ 'Save config' | t }}</button>
                  <button class="btn btn--ghost btn--sm" type="button" (click)="toggleRule(rule)">
                    {{ (rule.is_active ? 'Disable rule' : 'Enable rule') | t }}
                  </button>
                </div>
              } @else {
                <pre class="config">{{ rule.config_json }}</pre>
              }
            </section>
          }
        </div>
      }
    </div>
  `,
  styles: [
    `
      .method {
        margin: 8px 0 0;
        padding-left: 16px;
        font-size: 12px;
        color: var(--muted);
        line-height: 1.6;
      }
      .config {
        background: #f8fafc;
        border: 1px solid var(--line);
        border-radius: 8px;
        padding: 10px;
        font-size: 11.5px;
        overflow-x: auto;
      }
    `,
  ],
})
export class SurveillanceComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly tab = signal<'indicators' | 'events' | 'rules'>('indicators');
  readonly overview = signal<Overview | null>(null);
  readonly events = signal<EventRow[]>([]);
  readonly rules = signal<Rule[]>([]);
  readonly loading = signal(false);
  readonly running = signal(false);

  from = daysAgo(29);
  to = today();
  eventStatus = '';

  readonly badge = badgeClass;
  readonly label = title;

  periodText(from: string, to: string): string {
    return this.i18n.fill('Period {from} → {to}', {
      from: fmtDate(from, this.i18n.lang()),
      to: fmtDate(to, this.i18n.lang()),
    });
  }

  ruleType(rule: Rule): string {
    return this.i18n.fill('{type} rule · v{version}', {
      type: this.i18n.t(title(rule.rule_type)),
      version: rule.version,
    });
  }

  ngOnInit(): void {
    this.loadOverview();
    this.loadEvents();
    this.loadRules();
  }

  resetFilters(): void {
    this.from = daysAgo(29);
    this.to = today();
    this.loadOverview();
  }

  loadOverview(): void {
    this.loading.set(true);
    this.api.get<Overview>('/surveillance/overview', { from: this.from, to: this.to }).subscribe({
      next: (data) => {
        this.overview.set(data);
        this.loading.set(false);
      },
      error: (error: unknown) => {
        this.loading.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  loadEvents(): void {
    this.api.get<{ data: EventRow[] }>('/surveillance/events', { status: this.eventStatus, per_page: 50 }).subscribe({
      next: (response) => this.events.set(response.data),
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  loadRules(): void {
    this.api.get<{ data: Rule[] }>('/surveillance/rules').subscribe({
      next: (response) => this.rules.set(response.data),
      error: () => undefined,
    });
  }

  run(): void {
    this.running.set(true);
    this.api.post<{ rules_evaluated: number; signals_created: number; duplicates_skipped: number }>('/surveillance/run').subscribe({
      next: (result) => {
        this.running.set(false);
        this.toast.success(
          this.i18n.fill('{rules} rules evaluated · {signals} new signal(s) · {dupes} duplicate(s) skipped.', {
            rules: result.rules_evaluated,
            signals: result.signals_created,
            dupes: result.duplicates_skipped,
          }),
        );
        this.loadOverview();
        this.loadEvents();
      },
      error: (error: unknown) => {
        this.running.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  review(event: EventRow, decision: 'verify' | 'dismiss'): void {
    const notes = decision === 'dismiss' ? prompt(this.i18n.t('Reason for dismissal (required):')) : '';
    if (decision === 'dismiss' && !notes) {
      return;
    }
    this.api.post(`/surveillance/events/${event.id}/review`, { decision, notes }).subscribe({
      next: () => {
        this.toast.success(this.i18n.fill('Signal {state}.', {
          state: this.i18n.t(decision === 'verify' ? 'verified' : 'dismissed'),
        }));
        this.loadEvents();
        this.loadOverview();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  saveRule(rule: Rule): void {
    let config: unknown;
    try {
      config = JSON.parse(rule.config_json);
    } catch {
      this.toast.error(this.i18n.t('The configuration is not valid JSON.'));
      return;
    }
    this.api.put(`/surveillance/rules/${rule.id}`, { config, is_active: !!rule.is_active }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Rule configuration saved.'));
        this.loadRules();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  toggleRule(rule: Rule): void {
    this.api.put(`/surveillance/rules/${rule.id}`, { is_active: !rule.is_active }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t(rule.is_active ? 'Rule disabled.' : 'Rule enabled.'));
        this.loadRules();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  weeklySeries(rows: Overview['weekly_series']): SeriesPoint[] {
    return rows.map((row) => ({
      label: fmtDate(row.week_start, this.i18n.lang()),
      values: [
        { name: this.i18n.t('Rate /1000 patient-days'), value: row.positive_culture_rate_per_1000 ?? 0 },
      ],
    }));
  }
}
