import { Component, OnInit, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, fmtDate, title } from '../core/utils';

interface AlertDetail {
  alert: {
    id: number;
    alert_code: string;
    category: string;
    source: string;
    severity: string;
    priority: number;
    status: string;
    explanation: string;
    created_at: string;
    sla_due_at: string;
    unit_name: string;
    facility_name: string;
    patient_code: string | null;
    admission_code: string | null;
    admission_id: number | null;
    assigned_to_name: string | null;
    assigned_to: number | null;
    event_id: number | null;
  };
  event: {
    id: number;
    rule_name: string;
    rule_code: string;
    description: string;
    detected_at: string;
    status: string;
    basis_json: string;
    notes: string | null;
    verified_at: string | null;
  } | null;
  basis: Record<string, unknown>;
  notes: { id: number; note: string; author_name: string | null; created_at: string }[];
  investigation: { id: number; investigation_code: string; status: string } | null;
  reviewers: { id: number; full_name: string; role_code: string }[];
}

@Component({
  selector: 'app-alert-detail',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      @if (data(); as data) {
        <div class="page__head">
          <div>
            <a class="small" routerLink="/alerts">← {{ 'Alert queue link' | t }}</a>
            <h1>{{ data.alert.alert_code }}</h1>
            <p class="page__sub">
              {{ label(data.alert.category) | t }} · {{ data.alert.unit_name }} · {{ createdText(data.alert.created_at) }}
              <span [class]="badge(data.alert.status)">{{ label(data.alert.status) | t }}</span>
            </p>
          </div>
          <div class="btn-row">
            @if (data.investigation) {
              <a class="btn" [routerLink]="['/investigations', data.investigation.id]">{{ 'Open investigation' | t }}</a>
            }
            @if (data.alert.admission_id) {
              <a class="btn btn--ghost" [routerLink]="['/patients', data.alert.admission_id]">{{ 'Open patient record' | t }}</a>
            }
          </div>
        </div>

        <div class="grid grid--sidebar">
          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ 'Why this alert exists' | t }}</h2>
              <p class="summary-text">{{ data.alert.explanation }}</p>
              @if (data.event) {
                <div class="note" style="margin-top:12px">
                  <strong>{{ 'Rule:' | t }}</strong> {{ data.event.rule_name }} ({{ data.event.rule_code }})<br />
                  {{ data.event.description }}
                </div>
                <h3 style="margin-top:16px">{{ 'Evidence basis' | t }}</h3>
                <table class="table">
                  <tbody>
                    @for (entry of basisEntries(); track entry.key) {
                      <tr><td class="small muted" style="width:40%">{{ entry.key | t }}</td><td class="mono small">{{ entry.value }}</td></tr>
                    }
                  </tbody>
                </table>
              }
              <p class="note note--warn" style="margin-top:12px">
                {{ 'A signal is not a diagnosis. Review the clinical record before you verify an event.' | t }}
              </p>
            </section>

            <section class="card">
              <h2>{{ 'Review decision' | t }}</h2>
              @if (isClosed()) {
                <p class="empty-state">{{ 'This alert is closed. The decision is in the notes below.' | t }}</p>
              } @else if (auth.has('alerts.review')) {
                <div class="toolbar" style="margin-top:10px">
                  <label class="field">{{ 'Decision' | t }}
                    <select class="select" [(ngModel)]="decision">
                      <option value="verify">{{ 'Verify the surveillance event' | t }}</option>
                      <option value="dismiss">{{ 'Dismiss (reason required)' | t }}</option>
                      <option value="open_investigation">{{ 'Verify and open an investigation' | t }}</option>
                    </select>
                  </label>
                  @if (decision === 'open_investigation') {
                    <label class="field">{{ 'Investigation lead' | t }}
                      <select class="select" [(ngModel)]="leadId">
                        @for (reviewer of data.reviewers; track reviewer.id) {
                          <option [value]="reviewer.id">{{ reviewer.full_name }} ({{ label(reviewer.role_code) | t }})</option>
                        }
                      </select>
                    </label>
                  }
                </div>
                <label class="field" style="margin-top:10px">
                  {{ noteLabel() }}
                  <textarea class="textarea" [(ngModel)]="note" [placeholder]="'What did you check and what did you conclude?' | t"></textarea>
                </label>
                <div class="btn-row" style="margin-top:10px">
                  <button class="btn" type="button" (click)="review()" [disabled]="saving()">
                    {{ (saving() ? 'Saving…' : 'Record decision') | t }}
                  </button>
                </div>
              } @else {
                <p class="empty-state">{{ 'Your role can view alerts but not review them.' | t }}</p>
              }
            </section>

            <section class="card">
              <h2>{{ 'Alert notes' | t }}</h2>
              @for (entry of data.notes; track entry.id) {
                <div class="note-row">
                  <p class="small" style="margin:0">{{ entry.note }}</p>
                  <p class="small muted" style="margin:3px 0 0">{{ entry.author_name || ('System' | t) }} · {{ entry.created_at | nsDate:'datetime' }}</p>
                </div>
              }
              @if (data.notes.length === 0) {
                <p class="empty-state">{{ 'No notes yet.' | t }}</p>
              }
              <label class="field" style="margin-top:10px">{{ 'Add a note' | t }}
                <textarea class="textarea" [(ngModel)]="newNote" [placeholder]="'Document an action or a check.' | t"></textarea>
              </label>
              <button class="btn btn--ghost btn--sm" type="button" (click)="addNote()">{{ 'Add note' | t }}</button>
            </section>
          </div>

          <div class="grid" style="gap:16px; align-content:start">
            <section class="card">
              <h2>{{ 'Alert facts' | t }}</h2>
              <dl class="kv" style="margin-top:10px">
                <dt>{{ 'Priority' | t }}</dt><dd>P{{ data.alert.priority }} · {{ label(data.alert.severity) | t }}</dd>
                <dt>{{ 'Facility' | t }}</dt><dd>{{ data.alert.facility_name }}</dd>
                <dt>{{ 'Patient' | t }}</dt><dd class="mono">{{ data.alert.patient_code || ('Unit level' | t) }}</dd>
                <dt>{{ 'Source' | t }}</dt><dd class="mono small">{{ data.alert.source }}</dd>
                <dt>{{ 'SLA due' | t }}</dt><dd>{{ data.alert.sla_due_at | nsDate:'datetime' }}</dd>
                <dt>{{ 'Assignee' | t }}</dt><dd>{{ data.alert.assigned_to_name || ('Unassigned' | t) }}</dd>
              </dl>
              @if (auth.has('alerts.review')) {
                <label class="field" style="margin-top:12px">{{ 'Assign reviewer' | t }}
                  <select class="select" [(ngModel)]="assignTo">
                    <option value="">{{ 'Select reviewer' | t }}</option>
                    @for (reviewer of data.reviewers; track reviewer.id) {
                      <option [value]="reviewer.id">{{ reviewer.full_name }}</option>
                    }
                  </select>
                </label>
                <button class="btn btn--ghost btn--sm" type="button" (click)="assign()" [disabled]="!assignTo">{{ 'Assign' | t }}</button>
              }
            </section>

            @if (data.event) {
              <section class="card">
                <h2>{{ 'Surveillance event' | t }}</h2>
                <dl class="kv" style="margin-top:10px">
                  <dt>{{ 'Detected' | t }}</dt><dd>{{ data.event.detected_at | nsDate:'datetime' }}</dd>
                  <dt>{{ 'Status' | t }}</dt><dd><span [class]="badge(data.event.status)">{{ label(data.event.status) | t }}</span></dd>
                  <dt>{{ 'Verified' | t }}</dt><dd>{{ data.event.verified_at ? (data.event.verified_at | nsDate:'datetime') : ('Not yet' | t) }}</dd>
                </dl>
                @if (data.event.notes) {
                  <p class="note" style="margin-top:10px">{{ data.event.notes }}</p>
                }
              </section>
            }
          </div>
        </div>
      } @else {
        <p class="empty-state">{{ 'Loading alert…' | t }}</p>
      }
    </div>
  `,
  styles: [
    `
      .note-row {
        border-bottom: 1px solid var(--line);
        padding: 9px 0;
      }
    `,
  ],
})
export class AlertDetailComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);
  readonly auth = inject(AuthService);

  readonly data = signal<AlertDetail | null>(null);
  readonly saving = signal(false);

  decision: 'verify' | 'dismiss' | 'open_investigation' = 'verify';
  note = '';
  newNote = '';
  assignTo = '';
  leadId = '';

  readonly badge = badgeClass;
  readonly label = title;

  createdText(value: string): string {
    return this.i18n.fill('created {date}', { date: fmtDate(value, this.i18n.lang()) });
  }

  noteLabel(): string {
    return this.i18n.fill('Review note {mode}', {
      mode: this.i18n.t(this.decision === 'verify' ? '(optional)' : '(required)'),
    });
  }

  ngOnInit(): void {
    this.load();
  }

  basisEntries(): { key: string; value: string }[] {
    const basis = this.data()?.basis ?? {};
    return Object.entries(basis).map(([key, value]) => ({
      key: title(key),
      value: typeof value === 'object' ? JSON.stringify(value) : String(value),
    }));
  }

  isClosed(): boolean {
    const status = this.data()?.alert.status;
    return status === 'verified' || status === 'dismissed' || status === 'resolved';
  }

  assign(): void {
    if (!this.assignTo) {
      return;
    }
    this.api.post(`/alerts/${this.id()}/assign`, { assigned_to: Number(this.assignTo) }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Reviewer assigned.'));
        this.load();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  review(): void {
    if (this.decision !== 'verify' && !this.note.trim()) {
      this.toast.error(this.i18n.t('A documented reason is required.'));
      return;
    }
    this.saving.set(true);
    this.api
      .post<{ status: string; investigation_id: number | null }>(`/alerts/${this.id()}/review`, {
        decision: this.decision,
        note: this.note,
        lead_id: this.leadId ? Number(this.leadId) : null,
      })
      .subscribe({
        next: (response) => {
          this.saving.set(false);
          this.toast.success(this.i18n.t('Decision recorded.'));
          if (response.investigation_id) {
            void this.router.navigate(['/investigations', response.investigation_id]);
          } else {
            this.load();
          }
        },
        error: (error: unknown) => {
          this.saving.set(false);
          this.toast.error(this.api.errorMessage(error));
        },
      });
  }

  addNote(): void {
    if (!this.newNote.trim()) {
      return;
    }
    this.api.post(`/alerts/${this.id()}/notes`, { note: this.newNote }).subscribe({
      next: () => {
        this.toast.success(this.i18n.t('Note added.'));
        this.newNote = '';
        this.load();
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }

  private id(): string {
    return this.route.snapshot.paramMap.get('id') ?? '0';
  }

  private load(): void {
    this.api.get<AlertDetail>(`/alerts/${this.id()}`).subscribe({
      next: (response) => {
        this.data.set(response);
        if (!this.leadId && response.reviewers.length > 0) {
          this.leadId = String(response.reviewers[0].id);
        }
      },
      error: (error: unknown) => this.toast.error(this.api.errorMessage(error)),
    });
  }
}
