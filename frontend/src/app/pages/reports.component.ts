import { Component, OnInit, effect, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe } from '../core/i18n.pipes';
import { ToastService } from '../core/toast.service';
import { Unit } from '../core/models';
import { title, today, daysAgo } from '../core/utils';

interface ReportSection {
  heading: string;
  columns: string[];
  rows: (string | number)[][];
  note?: string;
}

interface Report {
  title: string;
  period: { from: string; to: string };
  data_source: string;
  generated_at: string;
  generated_by: string;
  completeness: { overall: string; checks: { label: string; complete: number; total: number; percent: string }[] };
  methodology: string[];
  limitations: string;
  sections: ReportSection[];
}

interface HistoryRow {
  id: number;
  report_type: string;
  period_start: string;
  period_end: string;
  generated_at: string;
  file_name: string;
  generated_by_name: string;
}

const DESCRIPTIONS: Record<string, [string, string]> = {
  daily_surveillance: ['Today\'s signals, alerts and review status by unit.', 'إشارات اليوم والتنبيهات وحالة المراجعة حسب الوحدة.'],
  weekly_surveillance: ['This week\'s surveillance activity with patient-day denominators.', 'نشاط الترصد لهذا الأسبوع مع مقامات أيام المريض.'],
  monthly_nicu: ['Monthly unit report with rates, alerts and verified events.', 'تقرير شهري للوحدة مع المعدلات والتنبيهات والأحداث المتحققة.'],
  infection_trends: ['Twelve-week positive culture rate and signal trend.', 'اتجاه معدل الزرع الإيجابي والإشارات خلال اثني عشر أسبوعًا.'],
  laboratory_summary: ['Specimen volumes, positive cultures and organism distribution.', 'أحجام العينات والزرعات الإيجابية وتوزيع الكائنات الدقيقة.'],
  investigation_report: ['Investigations opened in the period with status and lead.', 'التحقيقات المفتوحة في الفترة مع الحالة والمسؤول.'],
  alert_performance: ['Review completion and time to review.', 'نسبة إتمام المراجعة وزمن المراجعة.'],
  corrective_action_report: ['Corrective actions with owners, due dates and progress.', 'الإجراءات التصحيحية مع المالكين وتواريخ الاستحقاق والتقدم.'],
  data_quality: ['Record completeness and missing-data checks.', 'اكتمال السجلات وفحوص البيانات الناقصة.'],
};

const TYPE_LABELS_AR: Record<string, string> = {
  daily_surveillance: 'تقرير الترصد اليومي',
  weekly_surveillance: 'تقرير الترصد الأسبوعي',
  monthly_nicu: 'تقرير وحدة الحضانات الشهري',
  infection_trends: 'تقرير اتجاه العدوى',
  laboratory_summary: 'ملخص المختبر',
  investigation_report: 'تقرير التحقيقات',
  alert_performance: 'تقرير أداء التنبيهات',
  corrective_action_report: 'تقرير الإجراءات التصحيحية',
  data_quality: 'تقرير جودة البيانات',
};

@Component({
  selector: 'app-reports',
  standalone: true,
  imports: [FormsModule, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ t('rep.title') }}</h1>
          <p class="page__sub">{{ t('rep.sub') }}</p>
        </div>
      </div>

      <div class="toolbar card">
        <label class="field">{{ t('rep.type') }}
          <select class="select" [(ngModel)]="selected">
            @for (type of types(); track type.key) {
              <option [value]="type.key">{{ type.label }}</option>
            }
          </select>
        </label>
        <label class="field">{{ t('rep.from') }}<input class="input" type="date" [(ngModel)]="from" /></label>
        <label class="field">{{ t('rep.to') }}<input class="input" type="date" [(ngModel)]="to" /></label>
        <label class="field">{{ t('rep.unit') }}
          <select class="select" [(ngModel)]="nicuId">
            <option value="">{{ t('rep.allUnits') }}</option>
            @for (unit of units(); track unit.id) {
              <option [value]="unit.id">{{ unit.name }}</option>
            }
          </select>
        </label>
        <button class="btn" type="button" (click)="generate()" [disabled]="loading()">
          {{ loading() ? t('rep.generating') : t('rep.generate') }}
        </button>
        @if (report()) {
          <button class="btn btn--ghost" type="button" (click)="download('csv')">{{ t('rep.csv') }}</button>
          <button class="btn btn--ghost" type="button" (click)="download('pdf')">{{ t('rep.pdf') }}</button>
        }
      </div>

      <p class="small muted">{{ description() }}</p>

      @if (report(); as report) {
        <section class="card">
          <div class="card__head">
            <div>
              <h2>{{ report.title }}</h2>
              <p class="card__hint">
                {{ report.period.from | nsDate }} {{ t('rep.to') }} {{ report.period.to | nsDate }} · {{ report.data_source }} ·
                {{ t('rep.generatedAt') }} {{ report.generated_at | nsDate:'datetime' }} {{ t('rep.by') }} {{ report.generated_by }}
              </p>
            </div>
            <div class="btn-row">
              <button class="btn btn--navy btn--sm" type="button" (click)="summarize()" [disabled]="summarising()">
                {{ summarising() ? t('rep.summarising') : t('rep.summary') }}
              </button>
            </div>
          </div>

          @if (summary()) {
            <div class="note" style="margin-bottom:14px">
              <p style="margin:0 0 6px">{{ summary()?.summary }}</p>
              <p class="small muted" style="margin:0">{{ t('rep.generatedBy') }} {{ summary()?.generated_by }} · {{ summary()?.note }}</p>
            </div>
          }

          <div class="grid grid--3">
            <div>
              <h3>{{ t('rep.completeness') }}</h3>
              <p class="stat">{{ report.completeness.overall }}</p>
              @for (check of report.completeness.checks; track check.label) {
                <p class="small muted" style="margin:4px 0">{{ check.label }}: {{ check.percent }}</p>
              }
            </div>
            <div>
              <h3>{{ t('rep.methodology') }}</h3>
              <ul class="method">
                @for (line of report.methodology; track line) {
                  <li>{{ line }}</li>
                }
              </ul>
            </div>
            <div>
              <h3>{{ t('rep.limitations') }}</h3>
              <p class="small muted">{{ report.limitations }}</p>
            </div>
          </div>

          @for (section of report.sections; track section.heading) {
            <div class="divider"></div>
            <h3>{{ section.heading }}</h3>
            <div class="table-wrap" style="margin-top:8px">
              <table class="table">
                <thead>
                  <tr>
                    @for (column of section.columns; track column) {
                      <th>{{ column }}</th>
                    }
                  </tr>
                </thead>
                <tbody>
                  @for (row of section.rows; track $index) {
                    <tr>
                      @for (cell of row; track $index) {
                        <td class="small">{{ cell }}</td>
                      }
                    </tr>
                  }
                  @if (section.rows.length === 0) {
                    <tr><td [attr.colspan]="section.columns.length" class="table__empty">{{ t('rep.noRows') }}</td></tr>
                  }
                </tbody>
              </table>
            </div>
            @if (section.note) {
              <p class="note">{{ section.note }}</p>
            }
          }
        </section>
      } @else {
        <p class="empty-state">{{ t('rep.empty') }}</p>
      }

      <section class="card">
        <h2>{{ t('rep.history') }}</h2>
        <p class="card__hint">{{ t('rep.historyHint') }}</p>
        <div class="table-wrap" style="margin-top:10px">
          <table class="table">
            <thead><tr><th>{{ t('rep.colGenerated') }}</th><th>{{ t('rep.colType') }}</th><th>{{ t('rep.colPeriod') }}</th><th>{{ t('rep.colBy') }}</th><th>{{ t('rep.colFile') }}</th></tr></thead>
            <tbody>
              @for (row of history(); track row.id) {
                <tr>
                  <td class="small">{{ row.generated_at | nsDate:'datetime' }}</td>
                  <td class="small">{{ typeLabel(row.report_type) }}</td>
                  <td class="small">{{ row.period_start | nsDate }} {{ t('rep.to') }} {{ row.period_end | nsDate }}</td>
                  <td class="small">{{ row.generated_by_name || '—' }}</td>
                  <td class="mono small">{{ row.file_name }}</td>
                </tr>
              }
              @empty {
                <tr><td colspan="5" class="table__empty">{{ t('rep.noHistory') }}</td></tr>
              }
            </tbody>
          </table>
        </div>
      </section>
    </div>
  `,
  styles: [
    `
      .stat {
        font-size: 26px;
        font-weight: 700;
        color: var(--navy);
        margin: 6px 0;
      }
      .method {
        margin: 6px 0 0;
        padding-left: 16px;
        font-size: 12px;
        color: var(--muted);
        line-height: 1.6;
      }
    `,
  ],
})
export class ReportsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly types = signal<{ key: string; label: string }[]>([]);
  readonly units = signal<Unit[]>([]);
  readonly report = signal<Report | null>(null);
  readonly history = signal<HistoryRow[]>([]);
  readonly summary = signal<{ summary: string; generated_by: string; note: string } | null>(null);
  readonly loading = signal(false);
  readonly summarising = signal(false);

  selected = 'weekly_surveillance';
  from = daysAgo(29);
  to = today();
  nicuId = '';

  constructor() {
    effect(() => {
      this.i18n.lang();
      this.loadCatalog();
      this.loadHistory();
    });
  }

  ngOnInit(): void {
    this.api.get<{ data: Unit[] }>('/meta/units').subscribe({
      next: (response) => this.units.set(response.data),
      error: () => undefined,
    });
  }

  t(key: string): string {
    return this.i18n.t(key);
  }

  typeLabel(type: string): string {
    const known = this.types().find((entry) => entry.key === type);
    return known?.label ?? title(type);
  }

  description(): string {
    const entry = DESCRIPTIONS[this.selected];
    if (!entry) {
      return '';
    }
    return this.i18n.isArabic() ? entry[1] : entry[0];
  }

  private loadCatalog(): void {
    this.api.get<{ data: Record<string, string> }>('/reports/catalog', { lang: this.i18n.lang() }).subscribe({
      next: (response) => {
        const arabic = this.i18n.isArabic();
        this.types.set(
          Object.entries(response.data).map(([key, label]) => ({ key, label: arabic ? TYPE_LABELS_AR[key] ?? label : label })),
        );
      },
      error: () => undefined,
    });
  }

  generate(): void {
    this.loading.set(true);
    this.summary.set(null);
    this.api
      .get<{ report: Report }>(`/reports/${this.selected}`, { from: this.from, to: this.to, nicu_id: this.nicuId, lang: this.i18n.lang() })
      .subscribe({
        next: (response) => {
          this.report.set(response.report);
          this.loading.set(false);
          this.loadHistory();
        },
        error: (error: unknown) => {
          this.loading.set(false);
          this.toast.error(this.api.errorMessage(error));
        },
      });
  }

  summarize(): void {
    this.summarising.set(true);
    this.api.get<{ summary: string; generated_by: string; note: string }>(`/reports/${this.selected}/summary`, {
      from: this.from,
      to: this.to,
      nicu_id: this.nicuId,
      lang: this.i18n.lang(),
    }).subscribe({
      next: (response) => {
        this.summarising.set(false);
        this.summary.set(response);
      },
      error: (error: unknown) => {
        this.summarising.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }

  download(format: 'csv' | 'pdf'): void {
    this.api.download(`/reports/${this.selected}`, format, { from: this.from, to: this.to, nicu_id: this.nicuId, lang: this.i18n.lang() }).subscribe({
      next: (blob) => {
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${this.selected}_${this.from}_${this.to}.${format}`;
        link.click();
        URL.revokeObjectURL(url);
        this.loadHistory();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  private loadHistory(): void {
    this.api.get<{ data: HistoryRow[] }>('/reports/history', { lang: this.i18n.lang() }).subscribe({
      next: (response) => this.history.set(response.data),
      error: () => undefined,
    });
  }
}
