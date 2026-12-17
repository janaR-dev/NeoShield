import { Component, OnInit, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, fmtDate, title, today } from '../core/utils';

interface InvestigationData {
  investigation: {
    id: number;
    investigation_code: string;
    title: string;
    status: string;
    opened_at: string;
    closed_at: string | null;
    findings: string | null;
    closure_notes: string | null;
    lead_id: number | null;
    lead_name: string | null;
    alert_id: number | null;
    alert_code: string | null;
    alert_status: string | null;
    unit_name: string | null;
    patient_code: string | null;
    explanation: string | null;
    root_cause_json: string | null;
  };
  assignments: { id: number; full_name: string; role_code: string; team_role: string }[];
  actions: {
    id: number;
    description: string;
    owner_id: number | null;
    owner_name: string | null;
    due_date: string | null;
    status: string;
    progress: number;
    notes: string | null;
  }[];
  staff: { id: number; full_name: string; role_code: string }[];
}

@Component({
  selector: 'app-investigation-detail',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      @if (data(); as data) {
        <div class="page__head">
          <div>
            <a class="small" routerLink="/investigations">← {{ 'All investigations' | t }}</a>
            <h1>{{ data.investigation.title }}</h1>
            <p class="page__sub">
              {{ data.investigation.investigation_code }} · {{ openedText(data.investigation.opened_at) }} ·
              {{ leadText(data.investigation.lead_name) }}
              <span [class]="badge(data.investigation.status)">{{ label(data.investigation.status) | t }}</span>
            </p>
          </div>
          <div class="btn-row">
            @if (data.investigation.alert_id) {
              <a class="btn btn--ghost" [routerLink]="['/alerts', data.investigation.alert_id]">{{ 'Open source alert' | t }}</a>
            }
            <button class="btn btn--navy" type="button" (click)="summarize()" [disabled]="summarizing()">
              {{ (summarizing() ? 'Summarising…' : 'Generate summary') | t }}
            </button>
          </div>
        </div>

        @if (summary()) {
          <section class="card">
            <div class="card__head">
              <div>
                <h2>{{ 'Generated summary' | t }}</h2>
                <p class="card__hint">{{ summary()?.generated_by }} · {{ 'review before you use it' | t }}</p>
              </div>
              <button class="btn btn--ghost btn--sm" type="button" (click)="summary.set(null)">{{ 'Close' | t }}</button>
            </div>
            <p class="summary-text">{{ summary()?.summary }}</p>
            @if ((summary()?.gaps ?? []).length > 0) {
              <ul class="gaps">
                @for (gap of summary()?.gaps; track gap) {
                  <li>{{ gap }}</li>
                }
              </ul>
            }
            <p class="note">{{ summary()?.note }}</p>
            <p class="small muted">{{ sourcesText() }}</p>
          </section>
        }

        <div class="grid grid--sidebar">
          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ 'Findings' | t }}</h2>
              @if (auth.has('investigations.write')) {
                <label class="field" style="margin-top:10px">{{ 'Documented findings' | t }}
                  <textarea class="textarea" [(ngModel)]="findings" rows="5" [placeholder]="'What did the review find?' | t"></textarea>
                </label>
                <label class="field">{{ 'Closure notes' | t }}
                  <textarea class="textarea" [(ngModel)]="closureNotes" rows="3" [placeholder]="'Required when you close the investigation.' | t"></textarea>
                </label>
                <div class="rca">
                  <h3>{{ 'Root cause review' | t }}</h3>
                  <p class="card__hint">{{ 'Record the contributing factors before you close the case. This turns one event into a prevention lesson.' | t }}</p>
                  <div class="rca__grid">
                    @for (factor of factors; track factor) {
                      <label class="rca__item">
                        <input type="checkbox" [checked]="rootCause.includes(factor)" (change)="toggleFactor(factor, $any($event.target).checked)" />
                        {{ label(factor) | t }}
                      </label>
                    }
                  </div>
                  <label class="field" style="margin-top:8px">{{ 'Root cause note' | t }}
                    <textarea class="textarea" [(ngModel)]="rootCauseNote" rows="2" [placeholder]="'What contributed to this event?' | t"></textarea>
                  </label>
                </div>
                <div class="toolbar" style="margin-top:10px">
                  <label class="field">{{ 'Status' | t }}
                    <select class="select" [(ngModel)]="status">
                      <option value="open">{{ 'Open' | t }}</option>
                      <option value="in_progress">{{ 'In progress' | t }}</option>
                      <option value="pending_review">{{ 'Pending review' | t }}</option>
                      <option value="closed">{{ 'Closed' | t }}</option>
                    </select>
                  </label>
                  <label class="field">{{ 'Lead' | t }}
                    <select class="select" [(ngModel)]="leadId">
                      @for (member of data.staff; track member.id) {
                        <option [value]="member.id">{{ member.full_name }}</option>
                      }
                    </select>
                  </label>
                  <button class="btn" type="button" (click)="save()" [disabled]="saving()">
                    {{ (saving() ? 'Saving…' : 'Save investigation') | t }}
                  </button>
                </div>
                <p class="note note--warn" style="margin-top:10px">
                  {{ 'To close: findings, closure notes and a root cause review are required, and every corrective action must be completed or cancelled.' | t }}
                </p>
              } @else {
                <p class="summary-text">{{ data.investigation.findings || ('No findings recorded.' | t) }}</p>
                @if (data.investigation.closure_notes) {
                  <p class="note">{{ data.investigation.closure_notes }}</p>
                }
              }
            </section>

            <section class="card">
              <div class="card__head">
                <h2>{{ 'Corrective actions' | t }}</h2>
                <span class="small muted">{{ actionsCount(data.actions.length) }}</span>
              </div>
              <div class="table-wrap">
                <table class="table">
                  <thead><tr><th>{{ 'Action' | t }}</th><th>{{ 'Owner' | t }}</th><th>{{ 'Due' | t }}</th><th>{{ 'Progress' | t }}</th><th>{{ 'Status' | t }}</th></tr></thead>
                  <tbody>
                    @for (action of data.actions; track action.id) {
                      <tr>
                        <td class="small">{{ action.description }}</td>
                        <td class="small">{{ action.owner_name || '—' }}</td>
                        <td class="small">{{ action.due_date ? (action.due_date | nsDate) : '—' }}</td>
                        <td style="min-width:140px">
                          @if (auth.has('investigations.write')) {
                            <input class="input" type="number" min="0" max="100" [(ngModel)]="action.progress" style="width:70px" />
                          } @else {
                            <span class="small">{{ action.progress }}%</span>
                          }
                        </td>
                        <td>
                          @if (auth.has('investigations.write')) {
                            <select class="select" [(ngModel)]="action.status" (change)="updateAction(action)">
                              <option value="pending">{{ 'Pending' | t }}</option>
                              <option value="in_progress">{{ 'In progress' | t }}</option>
                              <option value="completed">{{ 'Completed' | t }}</option>
                              <option value="overdue">{{ 'Overdue' | t }}</option>
                              <option value="cancelled">{{ 'Cancelled' | t }}</option>
                            </select>
                          } @else {
                            <span [class]="badge(action.status)">{{ label(action.status) | t }}</span>
                          }
                        </td>
                      </tr>
                    }
                    @empty {
                      <tr><td colspan="5" class="table__empty">{{ 'No corrective actions yet.' | t }}</td></tr>
                    }
                  </tbody>
                </table>
              </div>

              @if (auth.has('investigations.write')) {
                <div class="divider"></div>
                <h3>{{ 'Add a corrective action' | t }}</h3>
                <div class="toolbar" style="margin-top:8px">
                  <label class="field" style="flex:1; min-width:240px">{{ 'Description' | t }}
                    <input class="input" [(ngModel)]="newAction.description" [placeholder]="'What will change?' | t" />
                  </label>
                  <label class="field">{{ 'Owner' | t }}
                    <select class="select" [(ngModel)]="newAction.owner_id">
                      <option value="">{{ 'Unassigned' | t }}</option>
                      @for (member of data.staff; track member.id) {
                        <option [value]="member.id">{{ member.full_name }}</option>
                      }
                    </select>
                  </label>
                  <label class="field">{{ 'Due date' | t }}
                    <input class="input" type="date" [(ngModel)]="newAction.due_date" />
                  </label>
                  <button class="btn btn--sm" type="button" (click)="addAction()">{{ 'Add action' | t }}</button>
                </div>
              }
            </section>
          </div>

          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ 'Investigation facts' | t }}</h2>
              <dl class="kv" style="margin-top:10px">
                <dt>{{ 'Alert' | t }}</dt><dd class="mono small">{{ data.investigation.alert_code || '—' }}</dd>
                <dt>{{ 'Unit' | t }}</dt><dd>{{ data.investigation.unit_name || '—' }}</dd>
                <dt>{{ 'Patient' | t }}</dt><dd class="mono">{{ data.investigation.patient_code || ('Unit level' | t) }}</dd>
                <dt>{{ 'Opened' | t }}</dt><dd>{{ data.investigation.opened_at | nsDate:'datetime' }}</dd>
                <dt>{{ 'Closed' | t }}</dt><dd>{{ data.investigation.closed_at ? (data.investigation.closed_at | nsDate:'datetime') : ('Open' | t) }}</dd>
              </dl>
              @if (data.investigation.explanation) {
                <p class="note" style="margin-top:12px">{{ data.investigation.explanation }}</p>
              }
            </section>

            <section class="card">
              <h2>{{ 'Team' | t }}</h2>
              @for (member of data.assignments; track member.id) {
                <p class="small" style="margin:8px 0">{{ member.full_name }} · {{ label(member.team_role) | t }}</p>
              }
              @if (data.assignments.length === 0) {
                <p class="small muted">{{ 'No team members assigned.' | t }}</p>
              }
              @if (auth.has('investigations.write')) {
                <div class="toolbar" style="margin-top:10px">
                  <label class="field">{{ 'Add member' | t }}
                    <select class="select" [(ngModel)]="newMember">
                      <option value="">{{ 'Select staff' | t }}</option>
                      @for (member of data.staff; track member.id) {
                        <option [value]="member.id">{{ member.full_name }}</option>
                      }
                    </select>
                  </label>
                  <button class="btn btn--ghost btn--sm" type="button" (click)="assign()" [disabled]="!newMember">{{ 'Assign' | t }}</button>
                </div>
              }
            </section>

            <section class="card">
              <h2>{{ 'Audit trail' | t }}</h2>
              <p class="card__hint">
                {{ 'Every decision, note and corrective action is logged in the platform audit trail. Open the administration page to read the log.' | t }}
              </p>
            </section>
          </div>
        </div>
      } @else {
        <p class="empty-state">{{ 'Loading investigation…' | t }}</p>
      }
    </div>
  `,
  styles: [
    `
      .gaps {
        margin: 10px 0;
        padding-left: 18px;
        color: #92400e;
        font-size: 12.5px;
      }
      .rca {
        margin-top: 12px;
        padding: 12px;
        border: 1px solid var(--line);
        border-radius: 8px;
        background: #f8fbfd;
      }
      .rca h3 {
        margin: 0 0 4px;
        font-size: 13px;
      }
      .rca__grid {
        display: flex;
        flex-wrap: wrap;
        gap: 6px 16px;
        margin-top: 8px;
      }
      .rca__item {
        display: flex;
        align-items: center;
        gap: 6px;
        font-size: 12.5px;
      }
    `,
  ],
})
export class InvestigationDetailComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly data = signal<InvestigationData | null>(null);
  readonly summary = signal<{ summary: string; generated_by: string; sources: string[]; note: string; gaps: string[] } | null>(null);
  readonly saving = signal(false);
  readonly summarizing = signal(false);

  findings = '';
  closureNotes = '';
  status = 'open';
  leadId = '';
  newMember = '';
  newAction = { description: '', owner_id: '', due_date: today() };
  readonly factors = ['line_care', 'hand_hygiene', 'staffing', 'equipment', 'environment', 'documentation'];
  rootCause: string[] = [];
  rootCauseNote = '';

  toggleFactor(factor: string, checked: boolean): void {
    if (checked) {
      this.rootCause = [...this.rootCause, factor];
    } else {
      this.rootCause = this.rootCause.filter((item) => item !== factor);
    }
  }

  readonly badge = badgeClass;
  readonly label = title;

  openedText(value: string): string {
    return this.i18n.fill('opened {date}', { date: fmtDate(value, this.i18n.lang()) });
  }

  leadText(name: string | null): string {
    return this.i18n.fill('lead {name}', { name: name || this.i18n.t('unassigned') });
  }

  actionsCount(count: number): string {
    return this.i18n.fill('{n} action(s)', { n: count });
  }

  sourcesText(): string {
    return this.i18n.fill('Sources: {list}', { list: (this.summary()?.sources ?? []).join(' · ') });
  }

  ngOnInit(): void {
    this.load();
  }

  save(): void {
    this.saving.set(true);
    this.api
      .put(`/investigations/${this.id()}`, {
        findings: this.findings,
        closure_notes: this.closureNotes,
        status: this.status,
        lead_id: this.leadId ? Number(this.leadId) : null,
        root_cause: { factors: this.rootCause, note: this.rootCauseNote },
      })
      .subscribe({
        next: () => {
          this.saving.set(false);
          this.toast.success(this.i18n.t('Investigation updated.'));
          this.load();
        },
        error: (error: unknown) => {
          this.saving.set(false);
          this.toast.error(this.api.errorMessage(error));
        },
      });
  }

  updateAction(action: { id: number; status: string; progress: number }): void {
    this.api.put(`/investigations/${this.id()}/actions/${action.id}`, {
      status: action.status,
      progress: action.status === 'completed' ? 100 : action.progress,
    }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Corrective action updated.'));
        this.load();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  addAction(): void {
    if (!this.newAction.description.trim()) {
      this.toast.error(this.i18n.t('Describe the corrective action.'));
      return;
    }
    this.api.post(`/investigations/${this.id()}/actions`, {
      description: this.newAction.description,
      owner_id: this.newAction.owner_id ? Number(this.newAction.owner_id) : null,
      due_date: this.newAction.due_date,
    }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Corrective action created.'));
        this.newAction = { description: '', owner_id: '', due_date: today() };
        this.load();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  assign(): void {
    if (!this.newMember) {
      return;
    }
    this.api.post(`/investigations/${this.id()}/assign`, { user_id: Number(this.newMember) }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Team member assigned.'));
        this.newMember = '';
        this.load();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  summarize(): void {
    this.summarizing.set(true);
    this.api
      .post<{ summary: string; generated_by: string; sources: string[]; note: string; gaps?: string[] }>(
        `/ai/investigations/${this.id()}/summarize`,
      )
      .subscribe({
        next: (response) => {
          this.summarizing.set(false);
          this.summary.set({ ...response, gaps: response.gaps ?? [] });
        },
        error: (error: unknown) => {
          this.summarizing.set(false);
          this.toast.error(this.api.errorMessage(error));
        },
      });
  }

  private id(): string {
    return this.route.snapshot.paramMap.get('id') ?? '0';
  }

  private load(): void {
    this.api.get<InvestigationData>(`/investigations/${this.id()}`).subscribe({
      next: (response) => {
        this.data.set(response);
        this.findings = response.investigation.findings ?? '';
        this.closureNotes = response.investigation.closure_notes ?? '';
        this.status = response.investigation.status;
        this.leadId = response.investigation.lead_id ? String(response.investigation.lead_id) : '';
        let stored: { factors?: string[]; note?: string } = {};
        try {
          stored = response.investigation.root_cause_json ? JSON.parse(response.investigation.root_cause_json) : {};
        } catch {
          stored = {};
        }
        this.rootCause = stored.factors ?? [];
        this.rootCauseNote = stored.note ?? '';
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }
}
