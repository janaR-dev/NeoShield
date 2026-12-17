import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { ApiService } from '../core/api.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe, TranslatePipe } from '../core/i18n.pipes';
import { badgeClass, title } from '../core/utils';

interface InvestigationRow {
  id: number;
  investigation_code: string;
  title: string;
  status: string;
  opened_at: string;
  closed_at: string | null;
  alert_id: number | null;
  alert_code: string | null;
  unit_name: string | null;
  patient_code: string | null;
  lead_name: string | null;
  action_total: number;
  action_completed: number;
}

@Component({
  selector: 'app-investigations',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, DateTextPipe],
  template: `
    <div class="page">
      <div class="page__head">
        <div>
          <h1>{{ 'Investigations' | t }}</h1>
          <p class="page__sub">
            {{ 'Each investigation records the lead, the team, findings, corrective actions and the closure decision.' | t }}
          </p>
        </div>
      </div>

      <section class="card">
        <div class="toolbar">
          <label class="field">{{ 'Status' | t }}
            <select class="select" [(ngModel)]="status" (change)="load()">
              <option value="">{{ 'All statuses' | t }}</option>
              <option value="open">{{ 'Open' | t }}</option>
              <option value="in_progress">{{ 'In progress' | t }}</option>
              <option value="pending_review">{{ 'Pending review' | t }}</option>
              <option value="closed">{{ 'Closed' | t }}</option>
            </select>
          </label>
          <button class="btn btn--ghost" type="button" (click)="load()">{{ 'Apply' | t }}</button>
          @if (loading()) {
            <span class="loading"><span class="spinner"></span>{{ 'Loading…' | t }}</span>
          }
        </div>

        <div class="table-wrap" style="margin-top:14px">
          <table class="table table--clickable">
            <thead>
              <tr><th>{{ 'Code' | t }}</th><th>{{ 'Title' | t }}</th><th>{{ 'Unit / patient' | t }}</th><th>{{ 'Lead' | t }}</th><th>{{ 'Actions' | t }}</th><th>{{ 'Opened' | t }}</th><th>{{ 'Status' | t }}</th></tr>
            </thead>
            <tbody>
              @for (row of rows(); track row.id) {
                <tr [routerLink]="['/investigations', row.id]">
                  <td class="mono small">{{ row.investigation_code }}</td>
                  <td>
                    <strong class="small">{{ row.title }}</strong>
                    @if (row.alert_code) {
                      <p class="small muted" style="margin:2px 0 0">{{ alertText(row.alert_code) }}</p>
                    }
                  </td>
                  <td class="small">{{ row.unit_name || '—' }}<br /><span class="muted mono">{{ row.patient_code || '' }}</span></td>
                  <td class="small">{{ row.lead_name || ('Unassigned' | t) }}</td>
                  <td class="small">{{ actionsText(row) }}</td>
                  <td class="small">{{ row.opened_at | nsDate }}</td>
                  <td><span [class]="badge(row.status)">{{ label(row.status) | t }}</span></td>
                </tr>
              } @empty {
                <tr><td colspan="7" class="table__empty">{{ 'No investigations match this filter.' | t }}</td></tr>
              }
            </tbody>
          </table>
        </div>
      </section>
    </div>
  `,
  styles: [
    `
      tr[routerLink] {
        cursor: pointer;
      }
    `,
  ],
})
export class InvestigationsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private i18n = inject(I18nService);

  readonly rows = signal<InvestigationRow[]>([]);
  readonly loading = signal(false);
  status = '';

  readonly badge = badgeClass;
  readonly label = title;

  alertText(code: string): string {
    return this.i18n.fill('Alert {code}', { code });
  }

  actionsText(row: InvestigationRow): string {
    return this.i18n.fill('{done} / {total} complete', { done: row.action_completed, total: row.action_total });
  }

  ngOnInit(): void {
    this.load();
  }

  load(): void {
    this.loading.set(true);
    this.api.get<{ data: InvestigationRow[] }>('/investigations', { status: this.status }).subscribe({
      next: (response) => {
        this.rows.set(response.data);
        this.loading.set(false);
      },
      error: (error: unknown) => {
        this.loading.set(false);
        this.toast.error(this.api.errorMessage(error));
      },
    });
  }
}
