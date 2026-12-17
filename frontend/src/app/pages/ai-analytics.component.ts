import { Component, OnInit, effect, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe } from '../core/i18n.pipes';
import { ToastService } from '../core/toast.service';
import { DataPoint, SeriesPoint } from '../core/models';
import { BarChartComponent } from '../shared/bar-chart.component';
import { LineChartComponent } from '../shared/line-chart.component';
import { badgeClass, title } from '../core/utils';

interface Prediction {
  id: number;
  metric: string;
  period_start: string;
  period_end: string;
  score: number;
  priority: string;
  is_anomaly: number;
  explanation: string;
  payload_json: string;
  model_version: string | null;
  unit_name: string | null;
  created_at: string;
}

interface Analytics {
  service: { available: boolean; detail: { status: string; model_version: string | null; trained_at: string | null } | null };
  model: { version: string; algorithm: string; trained_at: string; metrics_json: string } | null;
  predictions: Prediction[];
  summary: {
    anomalies_detected: number;
    scored_points: number;
    by_priority: Record<string, number>;
    score_distribution: DataPoint[];
  };
  trend: { label: string; values: Record<string, number> }[];
  features: { week_start: string; positive_culture_rate_per_1000: number | null; surveillance_events: number; patient_days: number }[];
  data_quality: { overall: string; checks: { label: string; complete: number; total: number; percent: string }[] };
}

@Component({
  selector: 'app-ai-analytics',
  standalone: true,
  imports: [FormsModule, DateTextPipe, BarChartComponent, LineChartComponent],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ t('ai.title') }}</h1>
          <p class="page__sub">{{ t('ai.sub') }}</p>
        </div>
        @if (auth.has('ai.run')) {
          <div class="btn-row">
            <label class="field">{{ t('ai.metric') }}
              <select class="select" [(ngModel)]="metric">
                <option value="positive_culture_rate_per_1000">{{ t('ai.metric.positive') }}</option>
                <option value="alerts">{{ t('ai.metric.alerts') }}</option>
                <option value="surveillance_events">{{ t('ai.metric.events') }}</option>
              </select>
            </label>
            <button class="btn" type="button" (click)="run()" [disabled]="running()">
              {{ running() ? t('ai.scoring') : t('ai.run') }}
            </button>
          </div>
        }
      </div>

      @if (data(); as data) {
        <div class="grid grid--kpi">
          <article class="card stat">
            <p class="stat__label">{{ t('ai.service') }}</p>
            <p class="stat__value" [style.color]="data.service.available ? 'var(--good)' : 'var(--amber)'">
              {{ data.service.available ? t('ai.online') : t('ai.offline') }}
            </p>
            <p class="small muted">{{ data.service.detail?.model_version || t('ai.fallback') }}</p>
          </article>
          <article class="card stat">
            <p class="stat__label">{{ t('ai.scored') }}</p>
            <p class="stat__value">{{ data.summary.scored_points }}</p>
            <p class="small muted">{{ t('ai.scoredHint') }}</p>
          </article>
          <article class="card stat">
            <p class="stat__label">{{ t('ai.flagged') }}</p>
            <p class="stat__value" style="color:var(--danger)">{{ data.summary.anomalies_detected }}</p>
            <p class="small muted">{{ t('ai.needReview') }}</p>
          </article>
          <article class="card stat">
            <p class="stat__label">{{ t('ai.completeness') }}</p>
            <p class="stat__value">{{ data.data_quality.overall }}</p>
            <p class="small muted">{{ t('ai.completenessHint') }}</p>
          </article>
        </div>

        <div class="grid grid--2">
          <section class="card">
            <h2>{{ t('ai.distTitle') }}</h2>
            <p class="card__hint">{{ t('ai.distHint') }}</p>
            <app-bar-chart [data]="data.summary.score_distribution" />
          </section>
          <section class="card">
            <h2>{{ t('ai.overTime') }}</h2>
            <app-line-chart [series]="trendSeries(data)" [caption]="t('ai.chartAnomalies')" />
          </section>
        </div>

        <div class="grid grid--sidebar">
          <section class="card">
            <div class="card__head">
              <div>
                <h2>{{ t('ai.explain') }}</h2>
                <p class="card__hint">{{ t('ai.explainHint') }}</p>
              </div>
            </div>
            @if (expanded()) {
              <div class="explain">
                <p class="summary-text">{{ expanded()?.explanation }}</p>
                <div class="grid grid--2">
                  <div>
                    <h3>{{ t('ai.contributors') }}</h3>
                    @for (item of contributors(expanded()!); track item.feature) {
                      <p class="small" style="margin:6px 0">
                        <strong>{{ item.feature }}</strong> · {{ t('ai.value') }} {{ item.value }} · {{ t('ai.deviation') }} {{ item.deviation }}σ
                      </p>
                    }
                    @if (contributors(expanded()!).length === 0) {
                      <p class="small muted">{{ t('ai.fallbackContrib') }}</p>
                    }
                  </div>
                  <div>
                    <h3>{{ t('ai.examine') }}</h3>
                    <p class="small">{{ reviewFocus(expanded()!) }}</p>
                    <h3 style="margin-top:10px">{{ t('ai.limitations') }}</h3>
                    <p class="small muted">{{ limitations(expanded()!) }}</p>
                  </div>
                </div>
                <button class="btn btn--ghost btn--sm" type="button" (click)="expanded.set(null)">{{ t('ai.close') }}</button>
              </div>
            }
            <div class="table-wrap">
              <table class="table table--clickable">
                <thead><tr><th>{{ t('ai.week') }}</th><th>{{ t('ai.tableMetric') }}</th><th>{{ t('ai.score') }}</th><th>{{ t('ai.priority') }}</th><th>{{ t('ai.flag') }}</th></tr></thead>
                <tbody>
                  @for (prediction of data.predictions; track prediction.id) {
                    <tr (click)="expanded.set(prediction)">
                      <td class="small">{{ prediction.period_start | nsDate }}</td>
                      <td class="small">{{ metricLabel(prediction.metric) }}</td>
                      <td>{{ prediction.score }}</td>
                      <td><span [class]="badge(prediction.priority)">{{ priorityLabel(prediction.priority) }}</span></td>
                      <td>
                        <span [class]="prediction.is_anomaly ? 'badge badge--alert' : 'badge badge--muted'">
                          {{ prediction.is_anomaly ? t('ai.yes') : t('ai.no') }}
                        </span>
                      </td>
                    </tr>
                  }
                  @empty {
                    <tr><td colspan="5" class="table__empty">{{ t('ai.emptyTable') }}</td></tr>
                  }
                </tbody>
              </table>
            </div>
          </section>

          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ t('ai.modelStatus') }}</h2>
              <dl class="kv" style="margin-top:10px">
                <dt>{{ t('ai.version') }}</dt><dd class="mono small">{{ data.service.detail?.model_version || data.model?.version || t('ai.na') }}</dd>
                <dt>{{ t('ai.trainedAt') }}</dt><dd>{{ data.service.detail?.trained_at ? (data.service.detail?.trained_at | nsDate:'datetime') : t('ai.na') }}</dd>
                <dt>{{ t('ai.algorithm') }}</dt><dd class="small">{{ t('ai.algorithmValue') }}</dd>
              </dl>
              @if (data.model) {
                <pre class="config">{{ data.model.metrics_json }}</pre>
              }
            </section>

            <section class="card">
              <h2>{{ t('ai.dataQuality') }}</h2>
              @for (check of data.data_quality.checks; track check.label) {
                <div class="quality">
                  <p class="small" style="margin:0 0 4px">{{ check.label }}</p>
                  <div class="quality__track"><span class="quality__fill" [style.width]="check.percent"></span></div>
                  <p class="small muted" style="margin:3px 0 0">{{ check.complete }} {{ t('ai.of') }} {{ check.total }} · {{ check.percent }}</p>
                </div>
              }
            </section>

            <section class="card">
              <h2>{{ t('ai.volume') }}</h2>
              <app-line-chart [series]="featureSeries(data)" [caption]="t('ai.volumeCaption')" />
            </section>
          </div>
        </div>

        <p class="note note--warn">{{ t('ai.warnNote') }}</p>
      } @else {
        <p class="empty-state">{{ t('ai.loading') }}</p>
      }
    </div>
  `,
  styles: [
    `
      .stat__label {
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--muted);
        margin: 0 0 6px;
      }
      .stat__value {
        font-size: 24px;
        font-weight: 700;
        color: var(--navy);
        margin: 0;
      }
      .explain {
        border: 1px solid var(--line);
        border-radius: 10px;
        padding: 14px;
        margin-bottom: 14px;
        background: #f8fbfe;
      }
      .config {
        background: #0b2545;
        color: #cfe6ff;
        border-radius: 8px;
        padding: 10px;
        font-size: 10.5px;
        overflow-x: auto;
        max-height: 180px;
      }
      .quality {
        margin-bottom: 12px;
      }
      .quality__track {
        height: 8px;
        background: #eef3f8;
        border-radius: 99px;
        overflow: hidden;
      }
      .quality__fill {
        display: block;
        height: 100%;
        background: linear-gradient(90deg, var(--teal), #38bdf8);
      }
      tr[role='button'] {
        cursor: pointer;
      }
    `,
  ],
})
export class AiAnalyticsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly data = signal<Analytics | null>(null);
  readonly running = signal(false);
  readonly expanded = signal<Prediction | null>(null);
  metric = 'positive_culture_rate_per_1000';

  readonly badge = badgeClass;

  constructor() {
    effect(() => {
      this.i18n.lang();
      this.load();
    });
  }

  ngOnInit(): void {
    // The effect in the constructor loads the data for the active language.
  }

  t(key: string): string {
    return this.i18n.t(key);
  }

  metricLabel(value: string): string {
    const keys: Record<string, string> = {
      positive_culture_rate_per_1000: 'ai.metric.positive',
      alerts: 'ai.metric.alerts',
      surveillance_events: 'ai.metric.events',
    };
    return keys[value] ? this.t(keys[value]) : title(value);
  }

  priorityLabel(value: string): string {
    const keys: Record<string, string> = { high: 'ai.priority.high', medium: 'ai.priority.medium', low: 'ai.priority.low' };
    return keys[value] ? this.t(keys[value]) : title(value);
  }

  load(): void {
    this.api.get<Analytics>('/ai/analytics', { lang: this.i18n.lang() }).subscribe({
      next: (response) => this.data.set(response),
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  run(): void {
    this.running.set(true);
    this.api.post<{ model: string; saved_predictions: number; alerts_created: number }>('/ai/run', { metric: this.metric, lang: this.i18n.lang() }).subscribe({
      next: (response) => {
        this.running.set(false);
        this.toast.success(this.i18n.fill('ai.runDone', {
          n: response.saved_predictions,
          model: response.model,
          alerts: response.alerts_created,
        }));
        this.load();
      },
      error: (error: unknown) => {
        this.running.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  contributors(prediction: Prediction): { feature: string; value: number; deviation: number }[] {
    const payload = this.parse(prediction);
    const items = payload['contributors'];
    if (!Array.isArray(items)) {
      return [];
    }
    return items.map((item: unknown) => {
      const entry = item as { feature?: string; value?: number; deviation?: number; direction?: string };
      return {
        feature: entry.feature ?? 'indicator',
        value: Number(entry.value ?? 0),
        deviation: Number(entry.deviation ?? 0),
      };
    });
  }

  reviewFocus(prediction: Prediction): string {
    return String(this.parse(prediction)['review_focus'] ?? 'Review the underlying surveillance records.');
  }

  limitations(prediction: Prediction): string {
    return String(this.parse(prediction)['limitations'] ?? 'Aggregated statistical signal only. Not a diagnosis.');
  }

  trendSeries(data: Analytics): SeriesPoint[] {
    const names: Record<string, string> = {
      Anomalies: this.t('ai.flagged'),
      'Scored points': this.t('ai.scored'),
    };
    return data.trend.map((row) => ({
      label: row.label,
      values: Object.entries(row.values).map(([name, value]) => ({ name: names[name] ?? name, value: Number(value) })),
    }));
  }

  featureSeries(data: Analytics): SeriesPoint[] {
    return data.features.map((row) => ({
      label: row.week_start,
      values: [{ name: this.t('ai.metric.events'), value: row.surveillance_events }],
    }));
  }

  private parse(prediction: Prediction): Record<string, unknown> {
    try {
      return JSON.parse(prediction.payload_json) as Record<string, unknown>;
    } catch {
      return {};
    }
  }
}
