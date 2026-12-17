import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { DataPoint, SeriesPoint, Unit } from '../core/models';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { KpiCardComponent } from '../shared/kpi-card.component';
import { LineChartComponent } from '../shared/line-chart.component';
import { BarChartComponent } from '../shared/bar-chart.component';
import { DonutChartComponent } from '../shared/donut-chart.component';
import { badgeClass, fmtDate, title, today, daysAgo } from '../core/utils';

interface Overview {
  range: { from: string; to: string };
  kpis: {
    total_admissions: number;
    active_admissions: number;
    surveillance_signals: number;
    alerts_pending: number;
    alerts_high_priority: number;
    verified_events: number;
    open_investigations: number;
    corrective_actions_pending: number;
  };
  charts: {
    events_over_time: RawSeries[];
    monthly_trend: RawSeries[];
    organism_distribution: DataPoint[];
    lab_status_distribution: DataPoint[];
    alerts_by_unit: DataPoint[];
    alert_status_distribution: DataPoint[];
    investigation_resolution: RawSeries[];
  };
  ai: { latest: AiPrediction[]; service: { available: boolean } } | null;
}

interface RawSeries {
  label: string;
  values: Record<string, number>;
}

interface AiPrediction {
  metric: string;
  score: number;
  priority: string;
  is_anomaly: number;
  explanation: string;
  created_at: string;
}

interface Activity {
  signals: { id: number; event_type: string; detected_at: string; status: string; patient_code?: string; unit_name: string }[];
  labs: { id: number; specimen_type: string; test_type: string; status: string; collected_at: string; patient_code?: string }[];
  incidents: { id: number; category: string; severity: string; reported_at: string; unit_name: string }[];
  actions: { id: number; description: string; due_date: string; status: string; progress: number }[];
}

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, DateTextPipe, KpiCardComponent, LineChartComponent, BarChartComponent, DonutChartComponent],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ greeting() }}{{ i18n.isArabic() ? '،' : ',' }} {{ firstName() }}</h1>
          <p class="page__sub">{{ rangeText() }}</p>
        </div>
        <div class="btn-row">
          @if (auth.has('surveillance.run')) {
            <button class="btn" type="button" (click)="runEngine()" [disabled]="running()">
              {{ running() ? ('Running rules…' | t) : ('Run surveillance rules' | t) }}
            </button>
          }
          <a class="btn btn--ghost" routerLink="/alerts">{{ 'Open alert queue' | t }}</a>
        </div>
      </div>

      <div class="toolbar card">
        <label class="field">
          {{ 'From' | t }}
          <input class="input" type="date" [(ngModel)]="from" (change)="load()" />
        </label>
        <label class="field">
          {{ 'To' | t }}
          <input class="input" type="date" [(ngModel)]="to" (change)="load()" />
        </label>
        <label class="field">
          {{ 'NICU unit' | t }}
          <select class="select" [(ngModel)]="nicuId" (change)="load()">
            <option value="">{{ 'All units in my scope' | t }}</option>
            @for (unit of units(); track unit.id) {
              <option [value]="unit.id">{{ unit.name }}</option>
            }
          </select>
        </label>
        <button class="btn btn--ghost" type="button" (click)="resetFilters()">{{ 'Reset' | t }}</button>
        @if (loading()) {
          <span class="loading"><span class="spinner"></span>{{ 'Loading…' | t }}</span>
        }
      </div>

      @if (overview(); as data) {
        <div class="grid grid--kpi">
          <app-kpi-card [label]="'NICU admissions' | t" [value]="data.kpis.total_admissions" [hint]="'In the selected period' | t" tone="navy" />
          <app-kpi-card [label]="'Under surveillance' | t" [value]="data.kpis.active_admissions" [hint]="'Active admissions' | t" />
          <app-kpi-card [label]="'Surveillance signals' | t" [value]="data.kpis.surveillance_signals" [hint]="'Generated in period' | t" />
          <app-kpi-card [label]="'Alerts awaiting review' | t" [value]="data.kpis.alerts_pending"
            [hint]="highPriorityHint(data.kpis.alerts_high_priority)" tone="critical" />
          <app-kpi-card [label]="'Verified events' | t" [value]="data.kpis.verified_events" [hint]="'Confirmed after review' | t" />
          <app-kpi-card [label]="'Open investigations' | t" [value]="data.kpis.open_investigations" [hint]="'Active follow-up' | t" tone="warn" />
          <app-kpi-card [label]="'Corrective actions' | t" [value]="data.kpis.corrective_actions_pending" [hint]="'Pending or in progress' | t" tone="warn" />
        </div>

        <div class="grid grid--2">
          <section class="card">
            <div class="card__head">
              <div>
                <h2>{{ 'Surveillance events over time' | t }}</h2>
                <p class="card__hint">{{ 'Daily signals, verified events and dismissed signals.' | t }}</p>
              </div>
            </div>
            <app-line-chart [series]="series(data.charts.events_over_time)" [caption]="'Surveillance events over time' | t" />
          </section>
          <section class="card">
            <div class="card__head">
              <div>
                <h2>{{ 'Alerts against reviewed alerts' | t }}</h2>
                <p class="card__hint">{{ 'Last six months from the alert register.' | t }}</p>
              </div>
            </div>
            <app-line-chart [series]="series(data.charts.monthly_trend)" [caption]="'Monthly alert review trend' | t" />
          </section>
        </div>

        <div class="grid grid--3">
          <section class="card">
            <h2>{{ 'Organisms in positive cultures' | t }}</h2>
            <p class="card__hint">{{ 'Laboratory finding only, not a verified infection.' | t }}</p>
            <app-donut-chart [data]="data.charts.organism_distribution" [caption]="'Organism distribution' | t" />
          </section>
          <section class="card">
            <h2>{{ 'Laboratory record status' | t }}</h2>
            <p class="card__hint">{{ 'Pending and unverified records weaken surveillance.' | t }}</p>
            <app-bar-chart [data]="data.charts.lab_status_distribution" />
          </section>
          <section class="card">
            <h2>{{ 'Alert status distribution' | t }}</h2>
            <app-donut-chart [data]="data.charts.alert_status_distribution" [caption]="'Alert status distribution' | t" />
          </section>
        </div>

        <div class="grid grid--sidebar">
          <section class="card">
            <div class="card__head">
              <h2>{{ 'Surveillance activity feed' | t }}</h2>
              <a class="small" routerLink="/surveillance">{{ 'Open surveillance dashboard →' | t }}</a>
            </div>
            @if (activity(); as feed) {
              <div class="grid grid--2">
                <div>
                  <h3 class="feed-title">{{ 'Latest signals' | t }}</h3>
                  @if (feed.signals.length === 0) {
                    <p class="empty-state">{{ 'No signals in this period.' | t }}</p>
                  }
                  <ul class="feed">
                    @for (signal of feed.signals; track signal.id) {
                      <li>
                        <span class="badge" [class]="badge(signal.status)">{{ label(signal.status) | t }}</span>
                        <p class="feed__main">{{ label(signal.event_type) | t }}</p>
                        <p class="feed__meta">{{ signal.patient_code || ('Unit level' | t) }} · {{ signal.unit_name }} · {{ signal.detected_at | nsDate:'datetime' }}</p>
                      </li>
                    }
                  </ul>
                </div>
                <div>
                  <h3 class="feed-title">{{ 'Laboratory updates' | t }}</h3>
                  <ul class="feed">
                    @for (lab of feed.labs; track lab.id) {
                      <li>
                        <span class="badge" [class]="badge(lab.status)">{{ label(lab.status) | t }}</span>
                        <p class="feed__main">{{ label(lab.specimen_type) | t }} · {{ lab.test_type }}</p>
                        <p class="feed__meta">{{ lab.patient_code || ('Hidden' | t) }} · {{ lab.collected_at | nsDate:'datetime' }}</p>
                      </li>
                    }
                  </ul>
                </div>
                <div>
                  <h3 class="feed-title">{{ 'Incident reports' | t }}</h3>
                  @if (feed.incidents.length === 0) {
                    <p class="empty-state">{{ 'No incidents reported.' | t }}</p>
                  }
                  <ul class="feed">
                    @for (incident of feed.incidents; track incident.id) {
                      <li>
                        <span class="badge" [class]="badge(incident.severity)">{{ label(incident.severity) | t }}</span>
                        <p class="feed__main">{{ label(incident.category) | t }}</p>
                        <p class="feed__meta">{{ incident.unit_name }} · {{ incident.reported_at | nsDate:'datetime' }}</p>
                      </li>
                    }
                  </ul>
                </div>
                <div>
                  <h3 class="feed-title">{{ 'Corrective actions' | t }}</h3>
                  @if (feed.actions.length === 0) {
                    <p class="empty-state">{{ 'No open corrective actions.' | t }}</p>
                  }
                  <ul class="feed">
                    @for (action of feed.actions; track action.id) {
                      <li>
                        <span class="badge" [class]="badge(action.status)">{{ label(action.status) | t }}</span>
                        <p class="feed__main">{{ action.description }}</p>
                        <p class="feed__meta">{{ dueText(action) }}</p>
                      </li>
                    }
                  </ul>
                </div>
              </div>
            } @else {
              <p class="empty-state">{{ 'The activity feed is empty.' | t }}</p>
            }
          </section>

          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <div class="card__head">
                <h2>{{ 'Unit comparison' | t }}</h2>
                <a class="small" routerLink="/surveillance">{{ 'Details →' | t }}</a>
              </div>
              <app-bar-chart [data]="data.charts.alerts_by_unit" />
            </section>
            @if (data.ai && auth.has('ai.read')) {
              <section class="card">
                <div class="card__head">
                  <h2>{{ 'AI anomaly detection' | t }}</h2>
                  <span class="badge" [class]="data.ai.service.available ? 'badge badge--good' : 'badge badge--warn'">
                    {{ (data.ai.service.available ? 'Model service online' : 'Model service offline') | t }}
                  </span>
                </div>
                @if (data.ai.latest.length === 0) {
                  <p class="empty-state">{{ 'No model scores yet. Open AI analytics and run detection.' | t }}</p>
                } @else {
                  <ul class="feed">
                    @for (prediction of data.ai.latest; track prediction.created_at + prediction.metric) {
                      <li>
                        <span class="badge" [class]="badge(prediction.priority)">{{ label(prediction.priority) | t }}</span>
                        <p class="feed__main">{{ scoreText(prediction) }}</p>
                        <p class="feed__meta">{{ prediction.created_at | nsDate:'datetime' }}</p>
                      </li>
                    }
                  </ul>
                }
                <a class="btn btn--ghost btn--sm" routerLink="/ai-analytics">{{ 'Open AI analytics' | t }}</a>
              </section>
            }
          </div>
        </div>
      } @else {
        <p class="empty-state">{{ 'No dashboard data. Check that the API is running.' | t }}</p>
      }
    </div>
  `,
  styles: [
    `
      .feed {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 10px;
      }
      .feed li {
        border-inline-start: 2px solid var(--line);
        padding-inline-start: 10px;
      }
      .feed__main {
        margin: 4px 0 2px;
        font-size: 13px;
        font-weight: 600;
        color: var(--text);
      }
      .feed__meta {
        margin: 0;
        font-size: 11.5px;
        color: var(--muted);
      }
      .feed-title {
        margin: 4px 0 10px;
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--muted);
      }
    `,
  ],
})
export class DashboardComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  readonly auth = inject(AuthService);
  readonly i18n = inject(I18nService);

  readonly overview = signal<Overview | null>(null);
  readonly activity = signal<Activity | null>(null);
  readonly units = signal<Unit[]>([]);
  readonly loading = signal(false);
  readonly running = signal(false);

  from = daysAgo(29);
  to = today();
  nicuId = '';

  readonly badge = badgeClass;
  readonly label = title;

  ngOnInit(): void {
    this.api.get<{ data: Unit[] }>('/meta/units').subscribe({
      next: (response) => this.units.set(response.data),
      error: () => undefined,
    });
    this.load();
  }

  load(): void {
    this.loading.set(true);
    const params = { from: this.from, to: this.to, nicu_id: this.nicuId };
    this.api.get<Overview>('/dashboard/overview', params).subscribe({
      next: (data) => {
        this.overview.set(data);
        this.loading.set(false);
      },
      error: (error: unknown) => {
        this.loading.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
    this.api.get<Activity>('/dashboard/activity', params).subscribe({
      next: (data) => this.activity.set(data),
      error: () => undefined,
    });
  }

  resetFilters(): void {
    this.from = daysAgo(29);
    this.to = today();
    this.nicuId = '';
    this.load();
  }

  runEngine(): void {
    this.running.set(true);
    this.api.post<{ signals_created: number; duplicates_skipped: number }>('/surveillance/run', {
      nicu_id: this.nicuId || null,
    }).subscribe({
      next: (result) => {
        this.running.set(false);
        this.toast.success(this.i18n.fill('{n} new signal(s) created, {d} duplicate(s) skipped.', {
          n: result.signals_created,
          d: result.duplicates_skipped,
        }));
        this.load();
      },
      error: (error: unknown) => {
        this.running.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  series(rows: RawSeries[]): SeriesPoint[] {
    return rows.map((row) => ({
      label: row.label,
      values: Object.entries(row.values).map(([name, value]) => ({ name: this.i18n.t(name), value: Number(value) })),
    }));
  }

  rangeText(): string {
    const data = this.overview();
    if (!data) {
      return '';
    }
    return this.i18n.fill(
      'Unit surveillance overview for {from} to {to}. Signals need human review before they become verified events.',
      { from: fmtDate(data.range.from, this.i18n.lang()), to: fmtDate(data.range.to, this.i18n.lang()) },
    );
  }

  highPriorityHint(count: number): string {
    return this.i18n.fill('{n} high priority', { n: count });
  }

  dueText(action: { due_date: string; progress: number }): string {
    return this.i18n.fill('Due {date} · {progress}% complete', {
      date: fmtDate(action.due_date, this.i18n.lang()),
      progress: action.progress,
    });
  }

  scoreText(prediction: AiPrediction): string {
    return this.i18n.fill('Score {score} · {metric}', {
      score: prediction.score,
      metric: this.i18n.t(title(prediction.metric)),
    });
  }

  greeting(): string {
    const hour = new Date().getHours();
    if (hour < 12) {
      return this.i18n.t('Good morning');
    }
    return this.i18n.t(hour < 17 ? 'Good afternoon' : 'Good evening');
  }

  firstName(): string {
    return (this.auth.user()?.full_name ?? '').split(' ')[0] ?? '';
  }
}
